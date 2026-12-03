# Several servers on one database

**What you will learn:** what goes wrong when two servers (or a web panel, or a tool) write the same rows of one MySQL
database, and which libdb features keep your data correct: `#[Version]`, `#[Counter]`, unique indexes, `refresh()` and
`invalidate()`.

libdb is built for one server per database. It also works with several, if you know the points below. (A SQLite file
belongs to one server. Several servers need MySQL.)

> [!NOTE]
> **How this is tested:** the four claims that matter most (a stale `#[Version]` write, `#[Counter]` deltas,
> `findOrCreate` on a unique key, `migrate()` on two servers at once) are run by **two real PocketMine processes** on one
> MySQL in CI; the rest of this page is checked with **two `Database` instances inside one PHP process** on one MySQL
> schema, which stand in for two servers. What each proves and what it does not is in
> [the last section](#what-the-tests-prove-and-what-they-do-not). The one-page overview of every guarantee is
> [Guarantees at a glance](guarantees.md).

## Loaded entities are a cache of this process

When a row is loaded, libdb keeps the object in memory and returns it again for every later finder (the *identity map*,
see [Entities](entities.md#rules-of-an-entity)). That is the reason it is fast, and the reason it can be **stale**: if
another server changes the row, your object does not notice. A finder never overwrites a loaded object either.

The tools, from cheap to strict:

| Tool | What it does |
|------|--------------|
| `$repo->refresh($entity)` | reloads the row now and drops your unsent changes |
| `findById($id, fresh: true)` | reads the row now, keeps your unsent changes (only columns without one are replaced) |
| `$repo->invalidate($entity)` / `invalidateAll()` | marks it stale: the next finder that meets the entity reads the row again and merges it, keeping unsent changes |
| `#[Version]` | turns a lost update into an error you can handle |
| `#[Counter]` | makes increments add up |
| a unique index | makes the database the judge of "who was first" |

`invalidate()` only takes effect when a finder meets the entity. An entity that you hold in your own map and read
through its properties is never reread by itself: call `refresh()` for it when you know that it changed (a message from
the other server, a command, a timer).

```php
// every 30 seconds, make the next lookup of any loaded Wallet read the row again
$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
    $this->db->entities(Wallet::class)->invalidateAll();
}), 20 * 30);
```

## Two servers change the same row

An `UPDATE` sets **only the columns you changed**. If server A changes `coins` and server B changes `nick`, both
changes survive. If both change `coins`, the later UPDATE wins and the earlier one is lost, unless you use one of these:

- **`#[Counter]`** sends `coins = coins + delta` instead of the new value. Server A adds 5 and server B adds 5: the
  row goes up by 10, whatever each one had cached. Use it for balances and statistics that only grow or shrink by
  amounts. A rejected UPDATE loses its delta.
- **`#[Version]`** is an optimistic lock: the UPDATE says `WHERE id = ? AND version = ?`. If another server changed the
  row first, no row matches, libdb reloads the entity, drops your change, and throws `StaleEntityException` from the
  flush. Read the entity again and apply your change again.

```php
#[TableName("wallets")]
final class Wallet extends Entity{
    #[Id] public string $owner;
    #[Version] public int $version = 0;
    #[Counter] public int $coins = 0;
}
```

For a read-modify-write that must be exact (a trade, a purchase), use a [transaction with `forUpdate()`](transactions.md#read-modify-write).

## `findOrCreate` is not atomic

`findOrCreate()` is "find, and if there is no row, queue an insert". Between the two steps another server (or, with two
overlapping calls, the same one) can insert the row. The **unique constraint is the only real arbiter**: the second INSERT
fails with a unique violation. So:

1. Make sure a unique index covers the criteria. An `#[Id]` already does. For a pair like `(owner, name)` use
   `#[UniqueIndex("group")]` on both properties.
2. Do not wait for the tick flush to find out. `yield from $repo->save($entity)` and handle the violation:

```php
/**
 * Returns the row of the player, creating it if no server has yet.
 *
 * @param EntityRepository<PlayerRow> $repo
 *
 * @return Generator<mixed, mixed, mixed, PlayerRow>
 */
public static function load(EntityRepository $repo, string $uuid) : Generator{
    $data = yield from $repo->findOrCreate(["uuid" => $uuid]);
    try{
        yield from $repo->save($data);                          // the INSERT is sent now
    }catch(EntityFlushException $e){
        if(!$e->isUniqueViolation()){
            throw $e;
        }
        // another server inserted the row first. $data was dropped (it is a plain object again): read the real row
        $data = yield from $repo->findOneBy(["uuid" => $uuid]);
        if($data === null){
            throw $e; // a different unique column clashed
        }
    }
    return $data;
}
```

This is a real function that the tests run (`PlayerRow` is an entity with `#[Id] string $uuid`). `save()` sends the INSERT now, so the
race is seen here and not in the tick flush.

If you skip step 2, a violation in the tick flush is only logged and given to `onError()`, and the entity you
hold is a plain object that is no longer stored. Its changes go nowhere.

## Schema changes and `migrate()`

- On MySQL `migrate()` runs under a named lock (`GET_LOCK`), by default with a 30 second wait: two servers that start at
  the same moment do not both apply a step. The second one waits, then sees every step as applied. If the first one takes
  longer than the wait, the second throws `MigrationLockException` and starts no step. Details, the option and what
  happens when the connection drops: [Schema: Two servers at once](schema.md#two-servers-at-once).
- On SQLite (one process in practice) every step starts with `BEGIN IMMEDIATE` and checks again whether it was applied.
- Each step runs in a transaction, and the step is recorded in `libdb_migrations` as its last statement. **On MySQL a DDL
  statement (`ALTER TABLE`...) cannot be rolled back**, so a step that fails after its DDL, or a server that stops
  before the version is recorded, leaves the DDL behind and the step runs again. Write steps that can run twice
  ([Schema: MySQL, DDL commits at once](schema.md#mysql-ddl-commits-at-once-so-a-step-can-half-apply)).
- `lockTimeout: null` turns the lock off (needed behind a proxy that does not keep one connection per session). Then start
  one server first, or rely on steps that can run twice.
- **Galera and Group Replication:** the lock is `GET_LOCK`, a user-level lock of **one MySQL server**. It is not replicated
  to the other nodes of a Galera cluster or the other members of a Group Replication group, so two plugin servers that are
  connected to **different nodes** can both hold "the" lock and both apply a step. The lock only protects servers that
  connect to the same node. Point every plugin server at **one writer node** (a single-primary setup, or one node behind the
  proxy for writes), or run `migrate()` from **one server** (start it first, or use `lockTimeout: null` on the others).
  Details: [Operating on MySQL](mysql.md#galera-and-group-replication).
- `createTable()` uses `CREATE TABLE IF NOT EXISTS`, so starting two servers together is harmless.

## What the tests prove, and what they do not

There are two kinds of test, and the difference matters.

### Two real server processes (CI)

`tests/server/run.sh multi` (the step "Run two servers on one MySQL (multi)" of the CI job "Real server (PocketMine, PHP 8.4)")
starts **two PocketMine-MP processes at the same time**, each with its own data folder, port, PHP process, worker threads
and ticks, on one MySQL 8.4 schema. Each runs the plugin of `tests/server/plugin` in a role (A or B,
[`Multi.php`](https://github.com/presentkim-pm/libdb/blob/main/tests/server/plugin/src/libdbtest/Multi.php)). The two wait for
each other at barriers (a file per barrier and role), and for the two races they hold their server thread for a few
milliseconds until the other one is there too, so that both statements leave at the same moment. Each writes a JSON result;
[`assert-multi.php`](https://github.com/presentkim-pm/libdb/blob/main/tests/server/assert-multi.php) checks both and reads the
final rows from MySQL. The job fails unless all of this holds:

| Claim on this page | What the two processes do | What is asserted |
|--------------------|---------------------------|------------------|
| `migrate()` on two servers at once applies each step once | both call `migrate("multi", [1 => ..., 2 => ...])` at the same moment; each step takes 2 s (`SELECT SLEEP(2)`) | each step ran once in total, and both on the same server; the other server ran none and waited at least 2 s; `libdb_migrations` has each step once; both return version 2 |
| `#[Counter]` deltas add up | both add 1 to the same row 100 times, one increment per tick, so the tick flush sends them | the row holds 200 |
| A stale `#[Version]` write is rejected | both load the row at version 0, then both change and `save()` it at the same moment | exactly one server gets `StaleEntityException`; the row is at version 1 with the note of the other server; the refused entity was reloaded with that row |
| `findOrCreate` races on a unique index, and the recovery above works | both find no row for the name (`findOrCreate`), then both `save()` at the same moment | exactly one server gets a unique violation (`isUniqueViolation()`) and recovers with `findOneBy()`; the table has one row; both servers hold that row's id |

Which server wins is not scripted and differs from run to run, so the test asserts the outcome that must hold for **either**
order. It does **not** choose the order in which the statements reach MySQL: the two servers leave the rendezvous within a
fraction of a millisecond of each other (each polls for the other's file every 0.2 ms), and MySQL decides.

### Two instances in one process (`mysql` group)

[`tests/MultiServerTest.php`](https://github.com/presentkim-pm/libdb/blob/main/tests/MultiServerTest.php)
opens **two independent `Database` instances** on one MySQL schema (two `Database::createDirect()` calls with the same
config) and lets them stand in for two servers. Each has its own connection, its own identity map and its own flush queue,
exactly like two servers. The class is in the `mysql` group, so it runs in every "MySQL" job of the
[CI workflow](https://github.com/presentkim-pm/libdb/blob/main/.github/workflows/ci.yml) (MySQL 8.0, 8.4 and 9.7, and 8.4
with PHP 8.5), and is skipped on SQLite.

| Claim on this page | Test in `MultiServerTest` | What it checks |
|--------------------|--------------------------|----------------|
| A stale `#[Version]` write is rejected and reported | `testAStaleVersionedWriteOfServerBIsRejectedAndBIsReloaded`, `testTheStaleWriteOfServerBIsReportedByTheSaveToo` | server A writes first; B's flush (and B's `save()`) throws `StaleEntityException`, B's entity is reloaded with A's values, and writing again after the reload succeeds with the next version |
| `#[Counter]` deltas add up | `testCounterDeltasOfBothServersAddUp` | both load the row, both change the counter before either flushes (5 and 7 give 12), then 20 interleaved rounds; the database holds the sum, and `findById(fresh: true)` shows it |
| `invalidate()`, `invalidateAll()`, `refresh()`, `findById(fresh: true)` see the other server's write | `testInvalidateAndFreshReadsSeeTheOtherServersWrite` | a plain finder on B answers with the old value (the cache is stale, by design), and each of the four tools reads A's committed value |
| `findOrCreate` races on a unique index, and the recovery above works | `testFindOrCreateRacingOnAUniqueIndexOneServerLosesAndRecovers`; the snippet itself runs in `DocsSnippetsTest::testLoadOrCreateReturnsTheRowThatTheOtherServerInsertedFirst` (SQLite, the other server's INSERT is injected between the two steps) | both find nothing and queue the same `#[Unique]` name; A's INSERT wins, B's `save()` throws `EntityFlushException` with `isUniqueViolation()`, B's entity is no longer managed, and `findOneBy()` returns A's row |
| A transaction finder sees the other server's committed row | `testATransactionFinderSeesTheOtherServersCommittedRow` | B's entity finder in `transaction()` (which reads with `FOR UPDATE`) returns A's committed value and a row that only A inserted, and so does `select()->forUpdate()` |

**What the in-process tests prove:** the SQL that libdb sends (`WHERE version = ?`, `coins = coins + ?`, the unique index, the
re-read of a transaction finder) behaves as described against a real MySQL when two clients with separate caches use it, and
the flush code reacts correctly to what MySQL answers.

### What none of this proves

- **The rows that only the in-process tests cover** (`invalidate()`, `refresh()`, `fresh: true`, the stale plain finder, the
  transaction finder) are proven with two connections in one process, run one step after the other in a fixed order (A
  flushes, then B flushes): they show the outcome of every ordering that they list, not that no other interleaving is
  possible. Two server threads, two ticks and two tick flushes that really overlap are only in the two-process test, and
  only for the four scenes above.
- **A few runs are not a proof of every interleaving.** Where two statements truly overlap, MySQL decides, and that is the
  part the [unique index and `#[Version]`](#two-servers-change-the-same-row) rely on: the database serialises them. The
  two-process test shows that two real servers get the outcome that this page promises, in the runs that CI makes; it cannot
  show that no run could differ.
- **Row locks that block.** `FOR UPDATE` is checked for what it reads, not for making the second server *wait* (one
  process cannot wait for itself), and the two-process test does not use it.
- **`migrate()` waits for a lock that a single MySQL server holds.** `GET_LOCK` is what serialises the two servers, and
  `GET_LOCK` is not something libdb implements. The two-process test connects both servers to the **same** MySQL server: a
  Galera cluster or a Group Replication group (where the lock is not shared between nodes, see
  [`migrate()` above](#schema-changes-and-migrate)) is not tested.
- **Two servers on different machines, or over a network with latency.** Both processes of the test run on one host.
- **Mixed libdb versions** on the two servers are not tested.

If your plugin depends on a guarantee that is only argued on this page, test it with two servers (or two test
instances like these) before you rely on it.

## Next

- Every guarantee in one table: [Guarantees at a glance](guarantees.md)
- Optimistic locks and exceptions: [Errors](errors.md)
- Locking rows: [Transactions](transactions.md)
- Adding a column to a live table: [Schema](schema.md)
