# Schema

**What you will learn:** how libdb creates tables, what its start-up check does and does not compare, how to add a
column to a live table, how numbered migrations work, and how text collation behaves.

## Creating tables

```php
yield from $db->entities(User::class)->createTable();   // an entity
yield from $db->createMissing($users, $posts);          // Table objects. List a referenced table before the ones that reference it
```

Both create the table (`CREATE TABLE IF NOT EXISTS`) and its indexes, then **check** a table that already exists. Use
`createTable()` for entities (the class is the definition) and `createMissing()` for `Table` objects of the DSL; the
second one does not take entity classes.

**Entities need no "ready" step.** `createTable()` and `addMissingColumns()` hold back every finder and write of that entity
class until they are done, so you can start them in `onEnable` and go on. `yield from` them only if you want to know that
they succeeded: a failure is also thrown into everything that was waiting for them. Raw and DSL queries (and
`createMissing()`) do **not** wait, and neither do the repositories of a transaction: create the tables before you open
one.

### What the check compares

The check compares **column names only** (case-insensitively): the defined columns must be exactly the columns of the
table. If not, it throws `SchemaMismatchException` with `getTable()`, `getMissingColumns()` and `getExtraColumns()`. A plugin
update that added a property therefore fails at startup with a clear message, instead of at the first query.

It does **not** compare: column types, nullability, default values, primary or unique keys, foreign keys, collation, or
whether an index exists. If you change `int` to `string` in a class, the check passes and the first query fails.
Changes of that kind need a migration (below).

The names are read from `PRAGMA table_info` on SQLite and `information_schema.COLUMNS` of the current schema on MySQL.

### Finding drift of types and nullability: `differences()`

Because the check above is names-only, a changed type or nullability is silent. To **detect** it without changing what
the check throws, ask for the differences yourself. It never throws for a difference and never changes the table, so
you can run it at start-up and log the result:

```php
foreach(yield from $db->entities(User::class)->schemaDifferences() as $d){
    $this->getLogger()->warning("Table drift: " . $d["column"] . " " . $d["aspect"] . ": code says " . $d["expected"] . ", database has " . $d["actual"]);
}
// for a Table object of the DSL:
$differences = yield from \kim\present\libdb\schema\SchemaInspector::differences($db, $users);
```

It returns a list (empty when everything matches or the table does not exist) of
`array{column: string, aspect: "type"|"nullable", expected: string, actual: string}`:

| `aspect` | `expected` / `actual` | Compared how |
|----------|-----------------------|--------------|
| `type` | the base type name in upper case: `INT`, `BIGINT`, `VARCHAR`, `TEXT`, `JSON`, `TINYINT`, `DOUBLE`... on MySQL; `INTEGER`, `TEXT`, `REAL`, `BLOB` on SQLite | By the **base name**: `VARCHAR(32)` and `VARCHAR(64)` are the same, `INT` and `BIGINT` are not. Read from `information_schema.COLUMNS.DATA_TYPE` (MySQL) and `PRAGMA table_info` (SQLite) |
| `nullable` | `NULL` or `NOT NULL` | `IS_NULLABLE` (MySQL) and `notnull` (SQLite). Primary key columns are skipped (SQLite does not report them as `NOT NULL`) |

What it still does **not** see: the length of a `VARCHAR`, default values, unique or primary keys, foreign keys,
collation and indexes (see below), and columns that exist on one side only (those are the job of the name check). On
MariaDB a `JSON` column is `LONGTEXT`, which counts as equal. SQLite types are free text, so a table created by hand
with other type names (`INT` instead of `INTEGER`) is reported too.

The method is a separate call on purpose: making `createTable()` throw for a type difference would stop plugins whose
tables worked until now. A report is a warning; fix it with a [migration](#migrations).
Tests: `SchemaInspectorTest` (SQLite, and the `mysql` job on every MySQL).

### Indexes on an existing table

- **SQLite:** the index statements are `CREATE INDEX IF NOT EXISTS`, and they run every time. An `#[Index]` that you add
  to a class appears on the existing table at the next start.
- **MySQL:** the indexes are part of `CREATE TABLE`, so they are only created with a **new** table. An `#[Index]` added later
  is never created on an existing table. Add it with a migration step: `CREATE INDEX idx_coins ON player_data (coins)`.

## Adding a column

```php
$added = yield from $db->entities(User::class)->addMissingColumns();   // list<string>, the names that were added
// for a Table:
$added = yield from \kim\present\libdb\schema\SchemaInspector::addMissingColumns($db, $users);
```

It adds the columns that the definition has and the table lacks, **if old rows can hold them**: nullable columns, or
columns with a default value (a property with a default in an entity). It refuses (throws `SchemaMismatchException`,
changes nothing) when a missing column is a primary key, is `#[Unique]`, or is `NOT NULL` without a default, and when the
table does not exist.

An additive change (a new nullable property, or one with a default) can therefore be handled at start-up:

```php
try{
    yield from $repo->createTable();
}catch(SchemaMismatchException $e){
    if($e->getMissingColumns() === [] || $e->getExtraColumns() !== []){
        throw $e;                           // something else is wrong: let the plugin fail loudly
    }
    yield from $repo->addMissingColumns();
    yield from $repo->createTable();        // check again
}
```

Dropping or renaming a column needs a migration step (recipes below). Until you do, `createTable()` throws
`SchemaMismatchException` with the old column in `getExtraColumns()`.

## Changes that the check cannot see

`SchemaMismatchException` is about **names only**. Everything else you change in a class is invisible to it: the type of
a property and whether it may be `null` (both visible to [`differences()`](#finding-drift-of-types-and-nullability-differences), which only reports), its default, `#[Unique]`, collation and indexes. The start-up check passes, and
the difference shows up later, as a failed query or as a constraint that is not there. Each of these needs a
[migration](#migrations) step. Run `migrate()` **before** `createTable()`, so that the check verifies the final layout.

The examples change the table `player_data` of [Getting started](getting-started.md). Put **one DDL statement in each step**
on MySQL (it commits after every one, see the note under the rules).

**Change the type of a column** (here `coins` from `INT` to `BIGINT`, the class got `#[Long] public int $coins`):

```php
use kim\present\libdb\Transaction;

$version = yield from $db->migrate("coinshomes", [
    // MySQL: the column is changed in place
    1 => function(Transaction $tx) : \Generator{
        yield from $tx->raw("ALTER TABLE player_data MODIFY COLUMN coins BIGINT NOT NULL DEFAULT 0")->run();
    },
]);
```

SQLite has no `ALTER COLUMN`: build the table again, copy the rows and swap. SQLite DDL runs inside the step's
transaction, so a failure leaves the old table as it was:

```php
1 => function(Transaction $tx) : \Generator{
    yield from $tx->raw("CREATE TABLE player_data_new (uuid VARCHAR(36) NOT NULL PRIMARY KEY, coins BIGINT NOT NULL DEFAULT 0)")->run();
    yield from $tx->raw("INSERT INTO player_data_new (uuid, coins) SELECT uuid, coins FROM player_data")->run();
    yield from $tx->raw("DROP TABLE player_data")->run();
    yield from $tx->raw("ALTER TABLE player_data_new RENAME TO player_data")->run();
},
```

Write the columns as the entity declares them (see [Entities](entities.md#types)); `createTable()` that follows
re-creates the indexes of the class on SQLite and compares the column names. Branch on the `type` of your config to
choose the MySQL or the SQLite step list. Test the step on a copy of the database first.

**Add an index (or a unique constraint) to an existing MySQL table.** libdb creates the indexes of a class on MySQL only
with a new table. Use the names libdb would have used (`idx_<table>_<columns>`, `uq_<table>_<columns>`, see
[Stability](stability.md#what-libdb-writes-into-your-database)), so that the table looks the same as a fresh one:

```php
2 => function(Transaction $tx) : \Generator{
    yield from $tx->raw("CREATE INDEX idx_player_data_coins ON player_data (coins)")->run();
},
3 => function(Transaction $tx) : \Generator{
    // fails if two rows already have the same value: find them first with GROUP BY ... HAVING COUNT(*) > 1
    yield from $tx->raw("CREATE UNIQUE INDEX uq_player_data_nick ON player_data (nick)")->run();
},
```

On SQLite you need no step: `createTable()` runs `CREATE INDEX IF NOT EXISTS` for every index of the class at each start (a
unique index fails the same way when there are duplicates).

**Rename a column** (the property was renamed, or has a new `#[ColumnName]`):

```php
4 => function(Transaction $tx) : \Generator{
    yield from $tx->raw("ALTER TABLE player_data RENAME COLUMN money TO coins")->run();
},
```

`RENAME COLUMN` needs MySQL 8.0 or SQLite 3.25 (3.24, the minimum of libdb, does not have it). Dropping the old column
instead is `ALTER TABLE ... DROP COLUMN` (SQLite 3.35). Do the rename before the new class is used: until then
`createTable()` reports the old name as extra and the new one as missing, and `addMissingColumns()` must **not** be used
for it, because it would add an empty column next to the old one.

**Change nullability, default or collation** the same way: `ALTER TABLE ... MODIFY COLUMN` on MySQL, rebuild the table on
SQLite. A collation change also changes which values count as equal, so a new unique index can fail
([Text and collation](#text-and-collation)).

## Names of indexes

libdb names the indexes it creates `idx_<table>_<columns>` and `uq_<table>_<columns>`. MySQL allows 64 characters for an
identifier, so a longer generated name is cut to the first 55 characters plus `_` and 8 hex digits of its SHA-1 hash
(64 in all), see [Operating on MySQL](mysql.md#strict-mode-and-key-length). To see the name that libdb gave an index (for a migration that
touches the same index), look at the table: `SHOW INDEX FROM homes` on MySQL, `PRAGMA index_list(homes)` on SQLite.

## Migrations

`migrate()` applies numbered steps once. Each step runs in its own transaction, in ascending version order. The applied
versions are stored per name in a table called `libdb_migrations`.

```php
use kim\present\libdb\Transaction;

$version = yield from $db->migrate("myplugin", [
    1 => function(Transaction $tx) : \Generator{
        yield from $tx->raw("CREATE TABLE IF NOT EXISTS homes (...)")->run();
    },
    2 => function(Transaction $tx) : \Generator{
        yield from $tx->raw("ALTER TABLE homes ADD COLUMN world TEXT NOT NULL DEFAULT 'world'")->run();
    },
    3 => function(Transaction $tx) use ($users) : \Generator{
        yield from $tx->update($users)->set($users->coins, $users->coins->plus(10))->all()->execute();
    },
]); // the highest applied version
```

Rules:

- `name` identifies the owner of the steps, normally your plugin name. 1 to 64 characters; an empty or longer name throws `InvalidArgumentException` naming it,
  before anything runs. Names are **case-sensitive** on both databases (the `name` column of `libdb_migrations` is
  `utf8mb4_bin` on MySQL, `BINARY` on SQLite): `Homes` and `homes` are two owners.
- Versions are integers from 1 up. **Gaps are allowed** (`1, 2, 10`). A version below 1 throws `InvalidArgumentException`.
  Steps run in ascending order whatever the order of the array.
- A step is recorded as applied in the same transaction, as its last statement. If the step throws, its transaction rolls
  back (on MySQL not its DDL, see below), the version is not recorded, **the later steps do not run**, and the exception reaches you. The next start tries it
  again.
- `migrate()` returns the highest applied version (0 when there is none). If the database holds a version **higher** than
  your highest step (a downgrade), nothing happens and that higher number is returned. libdb does not undo anything.
- Never change or renumber a step that has been released. Add a new one.
- Use `$tx`, never `$db`, inside a step. Give the step a long enough `read-timeout` on MySQL.

### MySQL: DDL commits at once, so a step can half-apply

> [!WARNING]
> MySQL commits implicitly after every DDL statement (`CREATE`, `ALTER`, `DROP`, `TRUNCATE`, ...). A step is a transaction
> on SQLite and the DDL rolls back with it. On MySQL it does not: **the DDL of a step that fails later stays, and the
> version is not recorded**, so the step runs again at the next start. The same happens when the server stops or the
> connection drops between the DDL and the `INSERT` that records the version. A plain `ALTER TABLE ... ADD COLUMN` then
> fails the second time with "duplicate column name", at every start, until you fix it by hand.

How to write steps that survive that:

1. **One DDL statement per step**, and nothing after it that can fail. MySQL 8 applies a single DDL statement completely or
   not at all.
2. **Make the step safe to run twice.** `CREATE TABLE IF NOT EXISTS` and `DROP TABLE IF EXISTS` already are. For
   `ADD COLUMN` and `CREATE INDEX` look first (MySQL has no `IF NOT EXISTS` for them; MariaDB does). This step reads the
   column list in the same transaction, so on a second run it does nothing; it is a real file that the tests run twice on
   SQLite and, in the `mysql` group, on MySQL:

```php
/**
 * A step that adds a column only when it is missing. On MySQL `ALTER TABLE` commits at once, so a step that
 * crashed after it (or lost the connection before its version was recorded) runs again at the next start.
 *
 * @return Generator<mixed, mixed, mixed, void>
 */
public static function addWorldColumn(Transaction $tx) : Generator{
    $found = yield from $tx->raw([
        "sqlite" => "SELECT 1 FROM pragma_table_info('homes') WHERE name = 'world'",
        "mysql" => "SELECT 1 FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homes' AND COLUMN_NAME = 'world'"
    ])->fetchAll();
    if($found === []){
        yield from $tx->raw("ALTER TABLE homes ADD COLUMN world VARCHAR(64) NOT NULL DEFAULT 'world'")->run();
    }
}
```

3. **Data steps** (`UPDATE`, `INSERT`) are transactional on both databases and roll back whole. Make them repeatable anyway
   when it is cheap: `INSERT IGNORE` (MySQL) or `INSERT OR IGNORE` (SQLite) or `upsert()`, and an `UPDATE` with a `WHERE`
   that no longer matches after the first run.
4. A step that must drop or rename something: check `information_schema` (MySQL) or `pragma_table_info` (SQLite) the same way.
5. To recover by hand after a half-applied step: look at the table, finish or undo the change, and start again. Do not insert
   rows into `libdb_migrations` unless you have checked that the step is complete.

### Two servers at once

On **MySQL** `migrate()` takes a named lock for the whole run, on one connection:
`GET_LOCK('libdb_migrate_<schema>_<name>', 30)` first, `RELEASE_LOCK` at the end (the name is shortened to a hash when
schema and migration name together are longer than the 64 characters that MySQL allows for a lock name; two servers
compute the same name). A second server that calls `migrate()` with the same name waits there. When it gets the lock it
reads the applied versions, finds them all applied and does nothing.

- The wait is 30 seconds by default: `$db->migrate($name, $steps, lockTimeout: 120)` changes it, `0` does not wait, and
  `null` runs without the lock. Keep it below `read-timeout` (60 s by default), or the client gives up first.
- If the lock is not free in time, `migrate()` throws `MigrationLockException` (a `DatabaseException`) with a message that
  says another server is migrating, and no step has run. A plugin should let that stop its start-up: the other server
  finishes, and the next start finds the work done.
- The connection that waits for the lock is one of your `worker-limit` connections for as long as it waits, and it runs
  every step too, so a pool of one cannot dead-lock on it.
- libdb checks before each step that the connection still holds the lock (`IS_USED_LOCK(...) = CONNECTION_ID()`). If the
  connection dropped meanwhile, the lock is gone with it: `migrate()` stops with `MigrationLockException` ("was lost")
  and the steps that were done stay done.
- Different names do not block each other: two plugins that use one schema migrate at the same time.
- **Galera and Group Replication: the lock is not shared between nodes.** `GET_LOCK` is a user-level lock of the one MySQL
  server that the connection is on. A Galera cluster does not replicate it to the other nodes, and neither does a Group
  Replication group to the other members. Two plugin servers that are connected to **different nodes** can both get the
  lock and both start the same step. So `migrate()`'s lock only protects servers that connect to the **same node**:
  point every plugin server at one writer node (a single-primary group, or one node for writes behind your proxy), or run
  `migrate()` from **one** server (start it first and let the others start after it is done, or pass `lockTimeout: null`
  on them). More in [Operating on MySQL](mysql.md#galera-and-group-replication).
- Locks are a feature of the server, so they need no privilege and no table. A proxy that hands each statement to another
  backend connection (a pooling mode of some proxies) breaks session locks, and so it breaks this; then pass
  `lockTimeout: null` and start one server first.

On **SQLite** there is no lock option. Every step starts with `BEGIN IMMEDIATE`, which takes the write lock of the file and
waits for it up to the busy timeout (5 seconds); inside that transaction libdb looks again whether the step was applied
meanwhile, and skips it if so. Two processes on one SQLite file are an unusual setup; they cannot apply a step twice, but
the one that waits longer than 5 seconds fails with a "database is locked" error (`isTransient()`).

The lock is tested: `MigrateLockTest` checks the SQL it sends (the lock around the steps on one connection, the timeout, the
name, a lost lock) with a scripted driver and, in the `mysql` group, with two real `Database` instances on one schema, where
B waits for a lock that A holds, fails with `MigrationLockException` after its timeout, and succeeds after A lets go.
Two real PocketMine processes on one MySQL server are tested in CI: both call `migrate()` at the same moment and the test
asserts that one applied both steps once while the other waited and applied none
([Several servers](multi-server.md#what-the-tests-prove-and-what-they-do-not)). A Galera or Group Replication cluster is not tested, and the lock does not work
across its nodes (next point).

**Fresh installs.** `migrate()` runs every step on a database that has none of them recorded, including a brand-new one.
A pattern that works for both: let step 1 create the original table (`CREATE TABLE IF NOT EXISTS`), let later steps alter
it, run `migrate()` **before** `createTable()`, and let `createTable()` verify that the final layout matches your class.

## Text and collation

Text columns are **case-sensitive on both databases**: SQLite's default collation is `BINARY`, and libdb creates MySQL text
columns with `COLLATE utf8mb4_bin` instead of the server default `utf8mb4_0900_ai_ci`, which ignores case and accents. So
`"Alex"` and `"alex"` are different values, also for `#[Unique]` columns.

| You want | Entity | Table DSL | SQLite | MySQL |
|----------|--------|-----------|--------|-------|
| exact comparison (default) | | | `BINARY` | `utf8mb4_bin` |
| player names that match without case | `#[CaseInsensitive]` | `->caseInsensitive()` | `NOCASE` | `utf8mb4_unicode_ci` |

- A table that **already exists** keeps the collation it was created with, and the column check does not compare it. A table
  that libasynql created on MySQL has the server's case-insensitive default: its unique indexes and comparisons are
  case-insensitive, while a table that libdb creates is not. If you move a plugin from libasynql, check this (a
  `"Alex"` / `"alex"` pair that was rejected before may be accepted now, or the other way round for lookups).
- `LIKE` is a separate matter: SQLite's `LIKE` ignores the case of ASCII letters whatever the column says. MySQL's follows
  the collation of the column. Escape user text with `Op::escapeLike()` ([Queries](queries.md#conditions)).
- `CaseInsensitive` on SQLite works for ASCII (`NOCASE`).

## Next

- Where SQLite and MySQL behave differently: [SQLite and MySQL differences](dialects.md)
- A bigger picture of what libdb sends: [Entities](entities.md)
- Errors of the start-up check: [Errors](errors.md)
- Moving from libasynql: [libasynql guide](libasynql.md)
