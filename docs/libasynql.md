# Moving from libasynql

**What you will learn:** what carries over unchanged (the config section and your `.sql` files), how each libasynql call
maps to libdb, what behaves differently, and a checklist to move a plugin over one step at a time.

libdb replaces [poggit/libasynql][libasynql-url]. You can keep your SQL and your config, and move to entities or the typed
DSL later, one query at a time.

## What carries over

| libasynql | libdb |
|-----------|-------|
| `config.yml` `database:` section | Works as it is. Pass it to `Database::create($this, $config->get("database"))` ([Configuration](configuration.md)) |
| `libasynql_version` key | Not needed. libdb does not read it, so it does no harm |
| `libasynql::create()` and `DataConnector` | `Database::create()` and `Database` |
| `$connector->close()` | `$db->close()` |
| SQL files and `executeSelect("name", $args)` | The same files with `$db->loadQueries()` and `$db->named("name", $args)->fetchAll()`, see [Query files](queries.md#query-files-libasynql-format), or Table objects and `$db->select(...)` |
| `executeInsert()` (returns the insert id) | `$db->insert(...)->insertId()`, `$db->raw(...)->insertId()` or `$db->named(...)->insertId()` |
| `executeChange()` (returns affected rows) | `$db->update(...)->execute()`, `$db->raw(...)->execute()` or `$db->named(...)->execute()` |
| `executeGeneric()` | `$db->raw(...)->run()`, `$db->named(...)->run()`, `$db->namedBatch(...)` for several statements, or `$db->createMissing(...)` for tables |
| `-- #  :name` placeholders | `:name` placeholders in `raw()` and in query files |
| `-- #  { dialect` blocks inside a query | One file per dialect (`loadQueries(["sqlite" => ..., "mysql" => ...])`), or a per-dialect array `["sqlite" => ..., "mysql" => ...]` for `raw()` |
| `list:` variables | A list parameter: `IN :ids` |
| callbacks | await-generator (`yield from`), or `$db->async(...)->then($ok, $err)`, see [Queries](queries.md#without-await-generator) |

The quickest way over is to keep your SQL: load your query files with `loadQueries()` (or paste each statement into
`$db->raw()`), then move queries to the DSL or to entities one at a time.

## What does not carry over

- **`{`/`}` substitution** of identifiers does not exist. Build table and column names through `Table` objects.
- **`-- #  { dialect` blocks inside one query** are not supported (see the table above).
- **`timestamp` variables** and defaults of lists are not supported in query files.
- **Callbacks.** libdb answers are generators. Your code becomes a generator started with `Await::f2c()`
  ([await-generator in 2 minutes](getting-started.md#await-generator-in-2-minutes)). Errors are exceptions
  (`DatabaseException`), thrown at the `yield from`, not a separate error callback.
- **Order of callbacks.** Do not rely on two queries finishing in the order you started them unless you `yield from` the
  first before you start the second ([ordering](transactions.md#ordering)). With one SQLite connection the order is the
  order sent, with a MySQL pool it is not guaranteed.
- **Thread of the answer.** Answers continue on the server thread, like libasynql callbacks. Do not use libdb objects in
  other threads.
- **Row shape.** `fetchAll()` of a raw or named query returns `list<array<string, int|float|string|null>>`: column name to
  value, as the driver returned it. A MySQL `DECIMAL` or a very large integer can be a string. The typed DSL
  (`ResultRow::get()`) and entities convert for you.
- **Collation.** libdb creates MySQL text columns case-sensitively (`utf8mb4_bin`). A table that libasynql created keeps the
  server default (case-insensitive). libdb does not change existing tables. See [Schema](schema.md#text-and-collation).
- **SQLite journal.** libdb opens SQLite files in WAL mode. The mode is stored in the file, so it stays after libdb
  has opened it once.

## Checklist

1. Add libdb and `sof3/await-generator` to your plugin (`composer require presentkim/libdb`, see the
   [README](../README.md#install)) and shade them into your phar.
2. Keep the `database:` section of your config. Remove `libasynql_version` when you like.
3. Replace `libasynql::create()` with `Database::create()`, and `close()` with a `try` / `catch` around `$db->close()`
   ([Getting started](getting-started.md#3-open-the-database-create-the-tables-close-it-again)).
4. Load your query files with `$db->loadQueries(["sqlite" => ..., "mysql" => ...])` and replace each
   `$connector->executeX("name", $args, $onSuccess, $onError)` with `yield from $db->named("name", $args)->fetchAll()` (or
   `execute()`, `insertId()`, `run()`). The query names stay the same.
5. Move the callback bodies into the generator, after the `yield from`. Put a `try` / `catch (DatabaseException $e)` where
   the `$onError` callback was.
6. Test with your existing database: nothing in it has to change.
7. Remove the libasynql virion from your plugin once nothing calls it.
8. Over time, move hot or repetitive queries to entities ([Entities](entities.md)), where a property assignment replaces
   an `UPDATE`.

Both libraries can be used in one plugin while you move over, each with its own connections. On a SQLite file, keep
writes to one library at a time to avoid lock waits.

## Next

- Everything about query files: [Queries](queries.md#query-files-libasynql-format)
- Entities, the main way to use libdb: [Entities](entities.md)

[libasynql-url]: https://github.com/poggit/libasynql
