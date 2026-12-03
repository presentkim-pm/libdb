# Several servers on one database

**What you will learn:** what goes wrong when two servers (or a web panel, or a tool) write the same rows of one MySQL
database, and which libdb features keep your data correct: `#[Version]`, `#[Counter]`, unique indexes, `refresh()` and
`invalidate()`.

libdb is built for one server per database. It also works with several, if you know the points below. (A SQLite file
belongs to one server. Several servers need MySQL.)

> [!NOTE]
> **How this is tested:** the guarantees of this page are checked with **two `Database` instances inside one PHP process**
> on one MySQL schema, which stand in for two servers. No test runs two PocketMine processes. What that proves and what
> it does not is in [the last section](#what-the-tests-prove-and-what-they-do-not). The one-page overview of every
> guarantee is [Guarantees at a glance](guarantees.md).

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
- `createTable()` uses `CREATE TABLE IF NOT EXISTS`, so starting two servers together is harmless.

## What the tests prove, and what they do not

The guarantees above are not only text. [`tests/MultiServerTest.php`](https://github.com/presentkim-pm/libdb/blob/main/tests/MultiServerTest.php)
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

**What this proves:** the SQL that libdb sends (`WHERE version = ?`, `coins = coins + ?`, the unique index, the re-read of a
transaction finder) behaves as described against a real MySQL when two clients with separate caches use it, and the flush
code reacts correctly to what MySQL answers.

**What this does not prove:**

- **Two connections in one PHP process are not two PocketMine processes.** There are no two server threads, two ticks or two
  tick flushes that really run at the same time. The tests run the two instances one step after the other in a
  fixed order (A flushes, then B flushes), so they show the outcome of every ordering that they list, not that
  no other interleaving is possible. Where two statements truly overlap, MySQL decides, and that is the part the
  [unique index and `#[Version]`](#two-servers-change-the-same-row) rely on: the database serialises them.
- **Row locks that block.** `FOR UPDATE` is checked for what it reads, not for making the second server *wait* (one
  process cannot wait for itself).
- **`migrate()` on two servers at once** is tested with two `Database` instances (`MigrateLockTest`, `mysql` group): B
  waits for a lock that A holds. Two real processes starting in the same second are not tested; MySQL's `GET_LOCK` is what
  serialises them, and `GET_LOCK` is not something libdb implements.
- The real-server job (`tests/server/run.sh`) starts **one** PocketMine process on the database, not two. There is no
  CI job with two server processes yet.

If your plugin depends on a guarantee that is only argued on this page, test it with two servers (or two test
instances like these) before you rely on it.

## Next

- Every guarantee in one table: [Guarantees at a glance](guarantees.md)
- Optimistic locks and exceptions: [Errors](errors.md)
- Locking rows: [Transactions](transactions.md)
- Adding a column to a live table: [Schema](schema.md)
