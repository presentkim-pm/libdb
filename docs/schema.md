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

Dropping or renaming a column needs a migration step. Until you do, `createTable()` throws `SchemaMismatchException`
with the old column in `getExtraColumns()`.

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

- `name` identifies the owner of the steps, normally your plugin name. At most 64 characters.
- Versions are integers from 1 up. **Gaps are allowed** (`1, 2, 10`). A version below 1 throws `InvalidArgumentException`.
  Steps run in ascending order whatever the order of the array.
- A step is recorded as applied in the same transaction, as its last statement. If the step throws, its transaction rolls
  back, the version is not recorded, **the later steps do not run**, and the exception reaches you. The next start tries it
  again.
- `migrate()` returns the highest applied version (0 when there is none). If the database holds a version **higher** than
  your highest step (a downgrade), nothing happens and that higher number is returned. libdb does not undo anything.
- Never change or renumber a step that has been released. Add a new one.
- Use `$tx`, never `$db`, inside a step. Give the step a long enough `read-timeout` on MySQL.

> [!NOTE]
> MySQL commits implicitly after every DDL statement (`CREATE`, `ALTER`, ...), so a step that fails after its DDL keeps
> that DDL, and the step runs again at the next start. Keep one DDL change per step on MySQL, and make steps safe to
> repeat when you can.

**Fresh installs.** `migrate()` runs every step on a database that has none of them recorded, including a brand-new one.
A pattern that works for both: let step 1 create the original table (`CREATE TABLE IF NOT EXISTS`), let later steps alter
it, run `migrate()` **before** `createTable()`, and let `createTable()` verify that the final layout matches your class.

**Several servers.** Two servers that start together may both run a step. See [Several servers](multi-server.md#schema-changes-and-migrate).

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

- A bigger picture of what libdb sends: [Entities](entities.md)
- Errors of the start-up check: [Errors](errors.md)
- Moving from libasynql: [libasynql guide](libasynql.md)
