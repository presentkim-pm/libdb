# Entities

**What you will learn:** how to describe a table as a class, which attribute and type gives which column, what state
an entity is in, **when** libdb sends SQL (and what survives a crash), how to find, save, remove and forget entities,
and how to model "many rows per player".

An *entity* is one row of a table as a PHP object. You write the class, libdb creates the table, loads rows as objects
and notices when you change a property. If you have not read [Getting started](getting-started.md) yet, start there.
All names are in the `kim\present\libdb\entity` namespace; attributes are in `kim\present\libdb\entity\attribute`.

```php
use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Index;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Transient;
use kim\present\libdb\entity\attribute\Unique;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

enum Rank : string{
    case MEMBER = "member";
    case ADMIN = "admin";
}

#[TableName("users")]
final class User extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(32), Unique]
    public string $name;
    #[Index]
    public int $coins = 0;
    public ?string $nick = null;
    public Rank $rank = Rank::MEMBER;  // a backed enum is stored as its value
    /** @var list<string> */
    public array $tags = [];           // stored as JSON
    #[Transient]
    public int $cacheOnly = 0;         // not stored
}
```

## Attributes

| Attribute | On | Meaning |
|-----------|----|---------|
| `#[TableName("name")]` | class | The table name. Without it: the class name in snake case (`PlayerData` becomes `player_data`) |
| `#[Id]` | property | The primary key. **Exactly one** property has it. It must not be nullable. A composite key is not supported: use a made-up number as the id ([below](#many-rows-per-player)) and a composite `#[UniqueIndex]` |
| `#[AutoIncrement]` | `#[Id]` property | The database makes up the id on insert. The property must be an `int`. It is filled in after the INSERT |
| `#[ColumnName("name")]` | property | Store the property in a column with another name |
| `#[Varchar(n)]` | string | `VARCHAR(n)` on MySQL. The default is 255 |
| `#[Text]` | string | A long `TEXT` column. It gets no SQL default |
| `#[Blob]` | string | `BLOB` (SQLite) or `LONGBLOB` (MySQL), for binary data. It gets no SQL default |
| `#[Long]` | int | 64-bit integer (`BIGINT` on MySQL). A plain `int` is `INT` there, which holds up to 2,147,483,647 |
| `#[Json]` | array | Stores an array as JSON. Arrays are stored as JSON without the attribute too, so it only documents intent |
| `#[Unique]` | property | No two rows may hold the same value |
| `#[Index]` | property | Adds an index. Several properties with the same group, `#[Index("group")]`, make one composite index in declaration order. Repeatable |
| `#[UniqueIndex]` | property | Like `#[Index]`, but unique. `#[UniqueIndex("group")]` makes one composite unique index. Repeatable |
| `#[CaseInsensitive]` | string | Compares, orders and enforces uniqueness without regard to case (SQLite `NOCASE`, MySQL `utf8mb4_unicode_ci`). Strings are case sensitive without it, on both databases |
| `#[Transient]` | property | Not stored and not tracked. The property is yours |
| `#[Version]` | int | The optimistic lock of the row, see [Versions and counters](#versions-and-counters) |
| `#[Counter]` | int, float | Changes are sent as `column = column + delta`, see [Versions and counters](#versions-and-counters) |

**Groups of indexes.** `#[Index("group")]` and `#[UniqueIndex("group")]` collect columns: all properties that name the
same group make **one** index over those columns, in the order the properties are declared. Without a group, each
property gets an index of its own. The name is only a label for the grouping (the index is called
`idx_<table>_<columns>`, or `uq_<table>_<columns>` for a unique one), and a group of `#[Index]` and one of
`#[UniqueIndex]` with the same label are two different indexes.

A default value in the class (`public int $coins = 0;`) becomes the `DEFAULT` of the column when it is an int, float,
string, bool or backed enum, and it is what a new object starts with. Only public, non-static properties are stored.

## Types

| Property type | Column on SQLite / MySQL | Notes |
|---------------|--------------------------|-------|
| `int` | `INTEGER` / `INT`, `BIGINT` with `#[Long]` | |
| `float` | `REAL` / `DOUBLE` | double precision on both |
| `bool` | `INTEGER` / `TINYINT(1)` | stored as 0 and 1 |
| `string` | `TEXT` / `VARCHAR(255)` | `#[Varchar(n)]`, `#[Text]` (`TEXT`) or `#[Blob]` (`BLOB` / `LONGBLOB`) change it |
| `array` | `TEXT` / `JSON` | read back as an array. An array property cannot be used as a finder criterion |
| backed enum | `TEXT` / `VARCHAR(64)` for string enums, `INTEGER` / `INT` for int enums | stored as the case value. A pure (not backed) enum is rejected |
| `DateTimeImmutable` | `INTEGER` / `BIGINT` | unix milliseconds. It comes back in UTC. Sub-millisecond parts are dropped |
| `?T` | the column of `T`, nullable | |

Anything else (`object`, `mixed`, union types, other classes, `DateTime`) cannot be stored: the class is rejected with a
`LogicException` that names the property, the first time it is used. Mark such a property `#[Transient]`. A class is
also rejected for: no `#[Id]`, two `#[Id]`, a readonly property that is not the id (the id may be readonly), a string
attribute on a non-string, `#[AutoIncrement]` on anything but an `int` id, and `#[Version]` or `#[Counter]` on a
nullable or wrong type.

## Rules of an entity

- **A new object is a plain object.** `new User()` is an ordinary PHP object until you give it to a repository. A property
  without a default must be set before `persist()`. The id of an `#[AutoIncrement]` entity is filled in by the INSERT.
- **Loading a row twice gives the same object.** A change made through one reference is seen by the other. This is the
  *identity map*. A query never overwrites an object that is already loaded: call `refresh()` if something else changed
  the row ([Several servers](multi-server.md)).
- **Loaded objects are created without running your constructor.** Anything your constructor sets up (a
  `#[Transient]` field, a cache) is missing. Override the protected `onLoad()` of `Entity`: it runs after a row was loaded
  and after `refresh()`, never for objects you created yourself.
- Once an entity is stored, assigning a value of the wrong type throws `InvalidArgumentException`, assigning the value
  it already has changes nothing, and the id cannot be changed. A stored entity cannot be cloned.
- A scalar property is read as a copy: `$r = &$user->coins; $r = 999;` changes `$r` only. Arrays are handed out by
  reference so that `$user->tags[] = "vip"` works. libdb compares the JSON of such an array at the next flush. Do not keep
  a reference to an array property across ticks; read the property again when you change it.
- One object can belong to one repository only. Persisting it again, into another repository or a transaction, throws a
  `LogicException`.
- Entities are held **weakly**. An object that nothing in your code references can be garbage collected, and the next
  finder loads it again. Keep the ones you rely on (a map of online players).

## Lifecycle

An entity is always in one of these states. `isManaged()` and `isPersisted()` of the repository tell them apart.

| State | How it gets there | `isManaged` | `isPersisted` | Can you change it? |
|-------|-------------------|-------------|---------------|--------------------|
| **New** | `new User()` | false | false | Yes. It is a plain object, nothing is tracked |
| **Queued** | `persist()`, `add()`, `save()` of a new object, `findOrCreate()` that created one | true | false | Yes. The INSERT is waiting to be sent |
| **Persisted** (managed) | loaded by a finder, or its INSERT succeeded | true | true | Yes. Changes are tracked and written |
| **Detached** | `remove()`, `evict()`, `deleteBy()` that matched it, a rolled-back transaction that loaded it, a vanished row, a closed database | false | false | Reading works. Changing it throws `LogicException`, except after the database was closed: that throws `DatabaseClosedException`, which is **not** a `LogicException` |

A rejected INSERT turns a queued entity into a **New** one again (it is dropped from the queue).

## When is SQL sent?

Two things are easy to mix up: *when libdb learns about your change* and *when the SQL goes out*.

| You call | In memory, when called | SQL is sent | If it fails |
|----------|------------------------|-------------|-------------|
| `$user->coins += 10` (assignment) | the entity is marked changed | the tick flush. `save()`, `flush()`, a finder or a transaction send it earlier | the next point |
| `$repo->persist($new)` | the entity is queued (`isManaged()` is true) | the tick flush | logged and given to `onError()`; the entity is dropped |
| `yield from $repo->add($new)` | queued when called | **right away** when you `yield from` it, otherwise with the tick flush | `EntityFlushException` thrown at the `yield from` |
| `yield from $repo->save($e)` | marked for writing when called | **right away** when you `yield from` it, otherwise with the tick flush | `EntityFlushException` or `StaleEntityException` thrown at the `yield from` |
| `yield from $repo->remove($e)` | detached when called | **right away** when you `yield from` it, otherwise with the tick flush | `EntityFlushException` thrown at the `yield from` (the entity is attached again) |
| `yield from $repo->deleteBy([...])` | matching loaded entities are detached when called | the DELETE **starts when called**, even without `yield from`. Queued writes that were waiting go first | `SqlException` thrown at the `yield from` |
| `yield from $repo->flush()` / `$db->flush()` | | **right away** | `EntityFlushException` |

Read "when called" as: the operation is registered when the call returns, even if you never `yield from` the result. The
returned generator only waits for the outcome. So a forgotten `yield from` on a write does not lose it, it only hides
its error.

**The tick flush.** When something changes, libdb schedules a task with a delay of 0 ticks. PocketMine runs it in the
scheduler pass **at the start of the next server tick** (50 ms at 20 TPS; the scheduler runs before the worlds and the
network of a tick), and the task takes everything that waits, changes and new rows of every repository, and sends it as
**one batch**: one trip to the worker and one transaction. Everything that changed before the task runs is in that
batch, so a change reaches the worker within one tick. It is not the end of the tick in which you changed something.
The [glossary](glossary.md#tick-flush) defines the term once. Rows of the same shape share one
multi-row `INSERT`. An `UPDATE` sets only the columns you changed (on MySQL, rows that changed the same columns share
one `UPDATE ... CASE`). The batch is all or nothing, see [Errors](errors.md#when-a-flush-fails).

**Finders see your own changes.** Before a finder (`findBy()`, `findOneBy()`, `findAll()`, `count()`, a `findById()`
miss, `refresh()`, `where()`) runs, it sends the writes that wait and waits for the ones on their way. This also holds
with several MySQL connections.

**What survives a crash.** A change that is only in memory is lost if the process dies:

| Moment | After a crash |
|--------|---------------|
| after assignment or `persist()`, before the tick flush ran | lost. This is the changes since the last tick flush, normally under 50 ms of work, but longer while a retry waits (up to 5 seconds, see [Errors](errors.md#when-a-flush-fails)) |
| `yield from save()` / `add()` / `remove()` returned | committed. On SQLite in WAL mode, a power loss can still lose the last few commits, a process crash cannot |
| `close()` returned | everything is written |

If a value must not be lost, `yield from $repo->save($entity)` before you tell the player it happened.

The tick flush exists with `Database::create()`. A `Database::createDirect()` database (tests) has no
scheduler: call `flush()`, `save()`, `add()`, `$db->flush()`, `$db->waitAll()` or `$db->close()`.

## Guarantees

What libdb promises about entity writes. `Database::create()` and several MySQL workers are assumed, as in a server.
([Transactions](transactions.md#guarantees) has the same for raw queries, and [Guarantees at a glance](guarantees.md) collects
them all with the test that proves each.)

| Question | Answer |
|----------|--------|
| **Is a tick flush atomic?** | Yes. The changes and new rows of **all repositories** that wait for it go out as one transaction (`BEGIN IMMEDIATE` on SQLite, `BEGIN` on MySQL, then `COMMIT`): all of it is written, or none. |
| **What if the database rejects one row?** | The batch is rolled back and its statements run again **one by one**: the valid rows are written, and the rejected one is reported ([Errors](errors.md#when-a-flush-fails)). So "all or nothing" holds for success, a temporary failure and an unknown outcome, not for a rejection. A temporary failure is not split, the batch is retried whole. |
| **Which isolation level?** | A batch only writes. On MySQL it runs in the isolation level of the server (`REPEATABLE READ` for InnoDB, changeable with `init-commands`), on SQLite it holds the write lock. `#[Version]` does not depend on the level: it is a single `UPDATE ... WHERE version = ?`. |
| **In what order do statements run?** | In a batch: all `INSERT`s, then all `UPDATE`s, then all `DELETE`s, across repositories. Between batches: one at a time, in the order they were started, also with several MySQL connections, so a later batch never commits before an earlier one. |
| **Is a batch ordered against my finders?** | Yes. A finder (and `refresh()`, `where()...fetch*()`, `count()`) first sends the writes that wait, **of every repository**, and waits for the batch that is in flight, so it sees your changes. A `findById()` that hits a loaded entity is a memory read and sends nothing. |
| **Do raw queries and the DSL see unsent entity changes?** | No. `$db->raw()`, `$db->select()` and the like do not flush entities. `yield from $repo->flush()` (or `$db->flush()`) before them when they must see your changes. |
| **Do two ticks overlap?** | No. A second batch waits for the first. A change made while a batch is in flight goes into the next one. |
| **What if the server crashes?** | The database holds a whole batch or none of it. Changes that were not sent yet are lost ([What survives a crash](#when-is-sql-sent)). |
| **What happens to the entities of a failed batch?** | Rejected rows are dropped (INSERT) or reverted (UPDATE) and named in the `EntityFlushException`. After a temporary failure they stay queued and are retried, after 1 s, then 2 s, 4 s and at most every 5 s. |
| **Several servers?** | Entities are cached per process. Another server's change is not seen until `refresh()`, `fresh: true` or `invalidate()`: [Several servers](multi-server.md). |

## Finding

```php
$repo = $db->entities(User::class);          // EntityRepository<User>
yield from $repo->createTable();             // see Schema

$user  = yield from $repo->findById(1);                                   // ?User. From memory if it is loaded
$admins = yield from $repo->findBy(["rank" => Rank::ADMIN], orderBy: ["coins" => "DESC"], limit: 10, offset: 0);
$one   = yield from $repo->findOneBy(["name" => "Steve"]);                // ?User
$count = yield from $repo->count(["rank" => Rank::ADMIN]);                // int
$all   = yield from $repo->findAll();                                     // list<User>, the whole table
$user  = yield from $repo->findById($id, fresh: true);                    // read the row now, even if it is loaded
```

- Criteria are `property => value`. All of them must match (`AND`). `null` matches `NULL`. A list matches any of its
  values (`["rank" => [Rank::ADMIN, Rank::MEMBER]]`). An unknown property, an array property or a value of the wrong type
  throws `InvalidArgumentException`.
- `orderBy` takes `property => "ASC"|"DESC"`.
- `findOrCreate($criteria, $init = null)`: the first match, or a **new** entity that is queued for INSERT. A new entity
  takes the criteria values as its properties. `$init` is a function `fn(User $u) => ...` that sets more properties
  and runs **only for a new** entity, before it is queued. The criteria values must be single values (no lists). This is the usual way
  to load a player on join.

```php
$player = yield from $repo->findOrCreate(["name" => "Steve"], fn(User $u) => $u->coins = 100);
```

`findOrCreate` is not atomic: see [Several servers](multi-server.md#findorcreate-is-not-atomic).

### Queries with the DSL

For conditions the criteria map cannot say, build them with the typed columns of the query DSL. `column()` returns the
column of a property, and `where()` starts an `EntityQuery<User>` that gives entities (loaded ones are reused).

```php
$coins = $repo->column("coins");
$rich = yield from $repo->where($coins->gt(100))->orderBy($coins->desc())->limit(10)->offset(20)->fetchAll(); // list<User>
$first = yield from $repo->where($coins->gt(100))->fetchOne();                                              // ?User
$n = yield from $repo->where($coins->gt(100))->count();                                                      // int
```

The conditions are described in [Queries](queries.md#conditions).

## Changing, saving, removing

```php
$user->coins += 10;                  // tracked. The UPDATE goes out with the tick flush, with changed columns only
$user->tags[] = "vip";               // arrays are tracked too

yield from $repo->save($user);       // send this entity's changes now and wait for them
yield from $repo->refresh($user);    // reload from the database. Drops unsent changes. Detaches the entity if the row is gone
yield from $repo->remove($user);     // $user is detached at once (reading works, changing throws); the DELETE follows
yield from $repo->flush();           // send everything of this repository now
$deleted = yield from $repo->deleteBy(["rank" => Rank::MEMBER]); // int, DELETE ... WHERE. Needs at least one criterion
```

### Forgetting, discarding, invalidating

```php
$repo->evict($user);                 // forget a saved object: true. false if a finder handed it out meanwhile
$repo->evict($user, force: true);    // forget it even with unsent changes (they are lost)
$repo->discardChanges($user);        // back to the saved values, no query
$repo->invalidate($user);            // the next finder that meets it reads the row again and merges it
$repo->invalidateAll();              // the same for every loaded entity of the class
$repo->isManaged($user);             // true if queued, loaded or inserted, and not removed, evicted or closed
$repo->isPersisted($user);           // true if the row exists (not only queued)
```

- `evict()` throws `LogicException` when the entity has an unsent change or a write in flight: `save()` first, or pass
  `force: true`. It also throws for an entity that is not stored and in a transaction repository. Use it for data that is
  not needed any more, such as a player who left.
- `invalidate()` keeps the unsent changes: only columns without one are replaced. `findById($id, fresh: true)` does the
  same read at once.
- After `$db->close()` loaded entities can still be read; changing, persisting or saving one throws
  `DatabaseClosedException`.

## Many rows per player

An entity has exactly one `#[Id]`, but a player can own many homes. Give the table its own made-up id, and make the
owner a column. Put a unique index over `(owner, name)` if the name identifies a home.

```php
#[TableName("homes")]
final class Home extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(36), UniqueIndex("owner_name")]
    public string $owner;
    #[Varchar(32), UniqueIndex("owner_name")]
    public string $name;
    public float $x = 0.0;
}

$home  = yield from $repo->findOrCreate(["owner" => $uuid, "name" => "base"]); // one home, found or created
$homes = yield from $repo->findBy(["owner" => $uuid], orderBy: ["name" => "ASC"]); // all homes of a player
yield from $repo->remove($home);
```

- The index is also what makes `findBy(["owner" => ...])` fast: the first column of a composite index serves queries on
  that column alone. Without any index on `owner` the finder scans the table.
- If you do not need unique names, use `#[Index] public string $owner;` instead.
- The whole example, with commands, is in [Getting started](getting-started.md#4-what-the-parts-do).

## Versions and counters

```php
#[TableName("wallets")]
final class Wallet extends Entity{
    #[Id] public string $owner;
    #[Version] public int $version = 0;  // optimistic lock: UPDATE ... WHERE version = ?, +1 on success
    #[Counter] public int $coins = 0;    // sends "coins = coins + delta", so concurrent changes add up
}
```

- `#[Version]`: an entity whose row changed in the database meanwhile throws `StaleEntityException` from the flush. It is
  reloaded and your change is dropped, so read and apply it again. The property is managed by libdb and cannot be assigned.
  The class may have one.
- `#[Counter]` works for `int` and `float`. Changing a counter by assignment sends the *difference* to what was read,
  so two servers that each add 5 give +10. A rejected UPDATE of a counter loses the delta.
- **An UPDATE of an entity with `#[Counter]` or `#[Version]` is never retried when its outcome is unknown** (the
  connection was lost while the server worked), because running `coins = coins + 5` or `WHERE version = ?` twice is not
  the same as running it once. The flush reports the entity in `getRevertedEntities()`: in memory it has its last saved
  values again, and in the database the change may or may not have been applied. Call `refresh()` and compare before you
  apply the delta again, see [Errors](errors.md#an-unknown-outcome-for-counters-and-versions).
- Rows with these attributes are updated one row at a time (one UPDATE each), not in a shared statement. That costs more
  statements on a big batch.

## Entities in transactions

Inside `$db->transaction(...)` use `$tx->entities(User::class)`. It shares the objects of `$db->entities(User::class)`: a
row that is already loaded is the same object in both.

```php
use kim\present\libdb\Transaction;

yield from $db->transaction(function(Transaction $tx) : \Generator{
    $user = yield from $tx->entities(User::class)->findById(1);
    $user->coins -= 50; // sent before COMMIT, restored if the body throws
});
```

- What you change through `$tx`, and the entities you persist through it, are sent in one batch right before `COMMIT`,
  never by the tick flush. That batch is sent **after the body returned**: if it fails, the transaction is rolled back and
  the exception is thrown from `transaction()`, not into the body ([Transactions](transactions.md#failures-inside-a-transaction)).
- A transaction finder always reads the row (`FOR UPDATE` on MySQL) and merges it into the shared object, except for
  columns with unsent changes. Finding, inside a transaction, an entity that was queued in the database after the
  transaction began throws `LogicException`: `yield from $repo->save()` first.
- On commit nothing more is needed, the objects are the same ones. On **rollback** the entities it touched get their
  earlier values back (and their unsent changes), entities it loaded or inserted are detached because the database no
  longer agrees with them, and entities it removed are alive again.
- An entity that a running transaction has loaded or enlisted belongs to that transaction until it ends. Everything that
  changes it meanwhile, including code outside the transaction, is written by the transaction and undone by its
  rollback. Keep other code away from such entities. `save()`, `remove()` and `refresh()` on the database repository wait
  for the transaction (from inside a transaction body they throw, because the body would wait for itself). One entity can
  be used by one running transaction at a time: another one that touches it throws `LogicException`.

More in [Transactions](transactions.md).

## Auto increment ids of queued rows

On SQLite the ids of one multi-row `INSERT` are consecutive and libdb computes them from the last one. MySQL may skip ids
inside a multi-row INSERT (`auto_increment_increment`, `innodb_autoinc_lock_mode`), so on MySQL every new row that needs
a generated id gets its own statement. They still travel in the same batch.

## Performance tips

- `findById()` of a loaded entity costs no query. Prefer it for hot paths, and keep loaded entities (a map of online
  players) instead of finding them again.
- A finder on a column without an index (`findBy(["nick" => "x"])`) scans the table. Add `#[Index]` or `#[Unique]` to the
  columns you search by. `findById()` uses the primary key.
- `findAll()` loads the whole table into memory. Use it for small tables (settings, ranks). For big ones filter, use
  `limit`, or aggregate in the database with the [DSL](queries.md).
- Entities are weak references, so evicting is only needed to free memory sooner. But a loaded entity that you still
  reference stays, so a map of every player that ever joined grows without bound.
- A tick that changes 1000 entities still sends one batch (one tick flush). Ten thousand single `save()` calls send ten thousand batches:
  assign, and let the tick batch them, unless you need to know the outcome.
- `#[Counter]` and `#[Version]` entities cost one UPDATE each.
- On SQLite, a batch is one transaction: a long batch holds the write lock, and other reads wait.

## Testing your plugin

`Database::createDirect(DatabaseConfig::sqlite(":memory:"))` runs every query on the calling thread, so a generator
finishes before the call returns and a test can run it with `Await::g2c()` and no server. It has no tick flush: call
`flush()` or `save()` yourself. libdb's own tests do this, see [`tests/docs/DocsExamplesTest.php`](https://github.com/presentkim-pm/libdb/blob/main/tests/docs/DocsExamplesTest.php).

## Next

- SQL for what entities cannot say: [Queries](queries.md)
- Two servers on one database: [Several servers](multi-server.md)
- What every exception means: [Errors](errors.md)
- Changing a class after release: [Schema](schema.md)
