# Changelog

All notable changes to libdb are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Stability

What is public API, which data formats libdb writes, and how deprecations work are described in
[docs/stability.md](docs/stability.md). In short: until 1.0 a minor version (0.x to 0.y) may contain breaking changes
and a patch version only fixes bugs. Every breaking change is listed under "Changed" with a "Breaking:" prefix, and every
deprecation under "Deprecated".

## Unreleased

First public version.

### Added

Entities
- Write one class with typed public properties and attributes (`#[TableName]`, `#[Id]`, `#[AutoIncrement]`,
  `#[ColumnName]`, `#[Varchar]`, `#[Text]`, `#[Blob]`, `#[Long]`, `#[Json]`, `#[Unique]`, `#[Index]`, `#[UniqueIndex]`,
  `#[Transient]`, `#[CaseInsensitive]`, `#[Version]`, `#[Counter]`) and libdb derives the table.
- `Database::entities()` and `Transaction::entities()` give an `EntityRepository` with `createTable()`,
  `addMissingColumns()`, `findById()`, `findBy()`, `findOneBy()`, `findAll()`, `count()`, `findOrCreate()`,
  `persist()`, `add()`, `save()`, `remove()`, `deleteBy()`, `refresh()`, `flush()`, `evict()`, `isManaged()`,
  `isPersisted()`, `column()` and `where()` (an `EntityQuery` with any condition of the query DSL, order, limit and
  offset).
- Changes are tracked: assigning a property or appending to an array property marks the entity as changed. All changes
  and new rows of a server tick are sent in one batch (changed columns only, one multi-row `INSERT` for rows of the
  same shape, generated ids filled in). A rejected row does not block the rest of the batch.
- Write methods register their effect when you call them, even if you do not `yield from` the result. The generator
  only waits for the answer. `waitAll()` and `close()` flush first, and a transaction flushes its entities before
  `COMMIT`.
- Finders wait for writes that are on their way, so they see your own changes. Loading the same row twice returns the
  same object.
- `createTable()` and `addMissingColumns()` are barriers: while one runs, the finders and writes of that entity class
  (from any repository object of the database) wait for it, and fail with its exception if it failed. A plugin does not
  need a "tables are ready" flag. Raw and DSL queries and `createMissing()` do not wait, and neither do repositories of
  a transaction.
- `Entity::onLoad()` runs after a row is loaded or refreshed.
- `#[Version]` is an optimistic lock (`StaleEntityException`), `#[Counter]` sends the difference instead of the value.
- `DateTimeImmutable` properties (stored as BIGINT milliseconds).
- `findById($id, fresh: true)`, `invalidate()`, `invalidateAll()` and `discardChanges()` for data that other servers
  change; `evict($entity, force: true)`. `evict()` returns `false` when a finder handed the object out since the last
  save, which makes the join/quit pattern safe.
- `EntityFlushException` names the entities that could not be written, sorted by what happened to them (dropped,
  reverted, queued, stale, missing). `close()` throws it for what could not be saved.

Queries and schema
- Typed table classes (`Table`, `Column`) with `integer`, `long`, `float`, `double`, `bool`, `varchar`, `text`, `blob`,
  `json` and `enum` columns, defaults, nullable columns, unique and primary keys (also composite), indexes and foreign
  keys.
- Query builders: `select` (where, joins, group by, having, order by, limit, offset, `distinct()`, `forUpdate()`,
  `count()`, `exists()`, `fetchValue()`), `insert` (with `orIgnore()`), `update`, `delete`, `upsert` and
  `batchInsert`. Values are type-checked: a value of the wrong type throws an `InvalidArgumentException` that names
  `table.column`, and PHPStan rejects it before that.
- Expressions: comparisons, `between`, `inList`, `like` (with an `escape` character), null checks, arithmetic,
  `Op::and/or/not`, `Op::raw`, `Op::literal`, `Op::countAll`, `Op::excluded`, `Op::escapeLike` (to match user text
  literally) and the aggregates `count`, `sum`, `avg`, `min` and `max`.
- Raw SQL with `?` and `:name` parameters, a list as the value of a parameter (`IN :ids`), and per-dialect SQL maps.
  `execute()` returns the affected rows, `insertId()` the generated id, `fetchValue()` the first value.
- libasynql-style query files: `Database::loadQueries()`, `named()` and `namedBatch()` read `-- #{` groups, `-- #&`
  separators and typed `:variables` (`string`, `int`, `float`, `bool`, `list:` and `?` prefixes).
- `createMissing()` creates tables and indexes and compares the column names of tables that exist
  (`SchemaMismatchException`). `SchemaInspector::addMissingColumns()` adds new nullable or defaulted columns.
  `migrate()` runs numbered migration steps once.
- Text columns are case-sensitive on both databases (MySQL `utf8mb4_bin`). `Column::caseInsensitive()` and
  `#[CaseInsensitive]` change that per column.

Documentation
- Install instructions for before the first tag (`dev-main`, a VCS repository entry) and after it (`~0.1.0`), how to get
  PHP 8.4 for PocketMine-MP and what a plugin prints on an older PHP, a `build.php` that makes a plugin phar, php-scoper
  settings for a shaded release, and how to install the DevTools plugin
  ([Getting started](docs/getting-started.md#6-run-it-on-a-server)). Every PHP listing there starts with `<?php` and
  `declare(strict_types=1);`, and the docs test checks that the pages show the tested files as they are.
- [SECURITY.md](SECURITY.md): report a vulnerability through GitHub private vulnerability reporting. A release that
  fixes data loss is flagged in this Changelog with `Data loss:` at the start of its entry
  ([Stability](docs/stability.md#security-reports-and-data-loss-fixes)). Nothing in "Unreleased" is a data-loss fix.
- Compatibility: MySQL 8.0 and 9.x are tested (a matrix over `mysql:8.0`, `mysql:8.4` and `mysql:9.7` in CI), the
  `VALUES()` deprecation of MySQL 8.0.20 in `upsert()` is documented ([Operating on MySQL](docs/mysql.md#server-versions-80-84-9x-and-mariadb)),
  and the README says that stock PocketMine-MP is not tested.
- What to alert on in `getStats()` ([Observability](docs/observability.md#what-to-alert-on)), how many threads libdb
  starts ([Configuration](docs/configuration.md#threads)), and the latency of a real server
  ([Performance](docs/performance.md#what-the-table-does-not-include-the-latency-of-a-real-server)).
- `docs/reference.md` starts with a "How to use this page" note and a one-line index of the classes, and lists the shared
  query-builder methods (`select()`, `insert()`, ...) under `Database` and `Transaction`.
- [Stability](docs/stability.md), [Compatibility](docs/compatibility.md), the entity [guarantees](docs/entities.md#guarantees),
  one table of [error codes](docs/errors.md#error-codes-at-a-glance), the recipe for an outcome-unknown write, the
  [worst-case shutdown time](docs/errors.md#how-long-can-shutdown-take) and a worked libasynql
  [before/after plugin](docs/libasynql.md#a-worked-example-homes-before-and-after).

Running and operating
- SQLite and MySQL on worker threads, with an await-generator API. `Database::async($generator)->then($ok, $err)` for
  plugins that do not use await-generator.
- Transactions that commit or roll back automatically, pinned to one connection (`Database::transaction()`). SQLite
  takes the write lock when the transaction begins (`BEGIN IMMEDIATE`); MySQL uses the isolation level of the server.
- `DatabaseConfig::fromArray()` reads a libasynql-like config section. `DatabaseConfig::sqlite()` and `mysql()` build
  one in code, and `Database::createDirect()` opens a database in the current thread for tests and tools.
- Config keys: `worker-limit` (1 to 16), `queue-limit` (default 10000, top level), MySQL `connect-timeout` (5 s),
  `read-timeout` (30 s), `socket`, `ssl` (`MysqlSsl`), `init-commands` and `debug-log`. The type aliases `sqlite3`,
  `sq3` and `mysqli` are accepted.
- Observability: `Database::getStats()` (`DatabaseStats`), `onSlowQuery()`, `onError()`, rate-limited error logs and a
  query log with `debug-log: true`.
- Exceptions: `DatabaseException` is the base class of everything libdb reports (`SqlException`,
  `EntityFlushException`, `StaleEntityException`, `DatabaseClosedException`, `SchemaMismatchException`).
  `SqlException` carries the failed SQL, `getErrorCode()`, `isTransient()`, `isOutcomeUnknown()` and
  `isUniqueViolation()`. `getDriverMessage()` is the message of the driver alone.
  The constructor and the factories of `SqlException` are `@internal`.
- Documentation and tooling: [Operating on MySQL and SQLite](docs/mysql.md), migration recipes for changes that the
  schema check cannot see, a rollback path and a chunked copy for the libasynql move, and `tools/benchmark.php --mysql`
  (CI prints the benchmark tables on PHP 8.4 and on MySQL).

### Changed

- A failed flush no longer loses work silently. After a temporary failure (lock timeout, deadlock, lost connection) new
  entities are queued again and changes are kept. The next try comes after 20 ticks, then 40, 80 and 100 ticks at most
  (5 seconds); a new change brings the next try forward, but never closer than one second to the failure. The batch is not split, so there is no busy
  timeout per statement.
- A rejected `INSERT` is dropped. A rejected `UPDATE` is reverted to the last saved values and reported with
  `EntityFlushException::getRevertedEntities()`; it never blocks later flushes or `close()`. An `INSERT` with unknown
  outcome is dropped and named. `DatabaseStats::$stuckEntities` is always 0 and is kept for compatibility.
- Using `$db` from the body of a `transaction()` (a query, a repository, `flush()` or `save()` that would wait for that
  transaction) throws a `LogicException` instead of hanging. Use the `Transaction` you were given.
- After `Database::close()`, sending a query, persisting, saving or changing an entity throws
  `DatabaseClosedException` (it was a `LogicException` in earlier snapshots). Work that was waiting at close fails with
  the same exception.
- A MySQL connection that was idle for more than 10 seconds is probed with `DO 1` before the next statement and replaced
  silently if the probe finds it dead: nothing of yours was sent. After error 2006 or 4031 libdb runs a statement again
  **once, only if it is a `SELECT` outside a transaction**. Any other statement (a raw `INSERT`, `UPDATE`, DDL, `BEGIN`) and
  a lost `COMMIT` fail with `isOutcomeUnknown()`, like error 2013 (a connection lost in the middle of a statement), instead
  of risking a double write: the error number alone does not prove that the statement was never sent. A 2006 after
  `read-timeout` is still treated as 2013. There is no setting to turn this off. The transient MySQL errors are 1040,
  1053, 1205, 1213, 2002, 2003, 2006, 3024 and 4031, and 2013 unless the outcome is unknown (an unknown outcome is never
  transient).
- An `UPDATE` of an entity with `#[Counter]` or `#[Version]` whose outcome is unknown is not retried: the entity is
  reverted and named in `getRevertedEntities()`, and the change may have been applied. The docs said that every `UPDATE`
  is retried; they now describe this ([Errors](docs/errors.md#an-unknown-outcome-for-counters-and-versions)).
- A generated index name (`idx_<table>_<columns>`, `uq_...`) longer than 64 characters, the limit of MySQL, is cut to its
  first 55 characters plus `_` and 8 hex digits of its SHA-1. Before, `createTable()` failed on MySQL with "identifier
  name is too long", and SQLite accepted the long name. The full table is in [docs/errors.md](docs/errors.md#error-codes-at-a-glance).
- `DatabaseConfig::sqlite()` has no `$workers` argument: SQLite always uses one connection.
- `Transaction` has no public internal methods. They live in an internal class.
- SQLite connections use WAL with `synchronous = NORMAL`, `temp_store = MEMORY` and a 16 MB page cache.

### Fixed

Entities
- The write queues of a transaction and of the database no longer mix, and a transaction waits for the writes that were
  queued before it. A rollback restores the values of the entities it touched.
- A transaction that commits an entity while an older flush of the database is queued or in flight is no longer
  overwritten by that flush.
- `save()`, `remove()` and `refresh()` of an entity that a running transaction uses wait for the transaction.
- `$r = &$entity->coins; $r = 999;` no longer bypasses change tracking. Persisting one object into two repositories
  throws.
- A transaction finder never returns a plain object for an entity that the database still has queued, and an object is
  never created twice for a row that is being inserted.
- Clear errors for a class that is not an `Entity`, an id of the wrong type and a criterion on an unknown property.
- Entity bookkeeping moved out of the object, so an entity has no public helper that could clash with your own members.

Transactions and connections
- A queue limit no longer rejects `COMMIT`, `ROLLBACK` or other queries of a transaction. That used to leave a
  transaction open on a pooled connection.
- On MySQL, a deadlock (1213) or a lost connection inside `transaction()` poisons the transaction: later statements
  and `COMMIT` fail instead of running in autocommit.
- A crashed worker thread fails its running queries at once and is replaced (a few times; a worker that ran without
  trouble for ten minutes gets its restarts back). A throwing callback no longer stops the delivery of other results,
  and a malformed job no longer kills a worker.
- `close()` fails queries and transactions that wait for a connection instead of leaving them hanging.

Queries and config
- Raw SQL: `?` inside quotes and comments is no longer counted as a placeholder (also in `Op::raw`), MySQL `#`
  comments and `--` comments are understood, and `raw()` says which parameter style it expected.
- `DatabaseConfig` rejects a missing `database:` section, a numeric YAML password, a `worker-limit` outside 1 to 16 and
  a SQLite path that leaves the data folder, with a clear message. The password is hidden from `var_dump()` and not
  chained into connection errors.
- `SqlException` messages contain an excerpt of the SQL.
