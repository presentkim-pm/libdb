# Changelog

All notable changes to libdb are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Stability

What is public API, which data formats libdb writes, and how deprecations work are described in
[docs/stability.md](docs/stability.md). In short: until 1.0 a minor version (0.x to 0.y) may contain breaking changes
and a patch version only fixes bugs. From the first tag on, every breaking change is listed under "Changed" with a "Breaking:" prefix, and every
deprecation under "Deprecated".

## 0.1.0 (unreleased)

The first release. Everything below is new; the "Changed", "Deprecated" and "Fixed" sections start with the next
release.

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
  and new rows that wait when the tick flush runs (a task that PocketMine runs at the start of the next server tick, see
  [the glossary](docs/glossary.md#tick-flush)) are sent in one batch (changed columns only, one multi-row `INSERT` for rows of the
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
  separators and typed `:variables` (`string`, `int`, `float`, `bool`, `list:` and `?` prefixes). `namedBatch()`
  returns one public `QueryResult` per statement (empty in generic mode, see its docblock).
- `createMissing()` creates tables and indexes and compares the column names of tables that exist
  (`SchemaMismatchException`). `SchemaInspector::addMissingColumns()` adds new nullable or defaulted columns.
  `migrate()` runs numbered migration steps once.
- Text columns are case-sensitive on both databases (MySQL `utf8mb4_bin`). `Column::caseInsensitive()` and
  `#[CaseInsensitive]` change that per column.
- `SchemaInspector::differences()` and `EntityRepository::schemaDifferences()` report differences in column type and
  nullability between the database and the definition (MySQL `information_schema`, SQLite `PRAGMA table_info`). They only
  report: `createTable()` still compares names only and never throws for them
  ([Schema](docs/schema.md#finding-drift-of-types-and-nullability-differences)).

Documentation
- Beginner path: one buildable plugin (Getting started, coins earned by breaking blocks, `onQuit` reduced to one line with `evict()` as an optional refinement), the README quick start is a pointer to it, publishing (shading) and DevTools are an optional last part, and the glossary has linkable entries.
- Multi-server guarantees are backed by `tests/MultiServerTest.php` (two `Database` instances on one MySQL in the
  `mysql` CI group: `#[Version]`, `#[Counter]`, `invalidate`/`fresh`, `findOrCreate` with a unique index, transaction
  finders), and [Several servers](docs/multi-server.md#what-the-tests-prove-and-what-they-do-not) says what that does and
  does not prove.
- CI inputs are pinned (PocketMine PHP binary `php-build-524`, Axolotl-PM 5.51.3, php-scoper 0.18.20) and a weekly
  "Latest inputs" job (not blocking) runs the floating versions; the real-server job also runs PHP 8.5, and the MySQL job
  PHP 8.5 on MySQL 8.4. [Compatibility](docs/compatibility.md#exact-versions-that-ci-runs) names the exact versions, says
  that stock PocketMine-MP is allowed by `composer.json` but untested, and limits "Tested" to what CI runs.
- [Performance](docs/performance.md#on-a-busy-server): the real-server run now also measures a server with a 40 ms busy
  task in every tick, with opcache on, and a note on the cost of network latency to MySQL.
- Install instructions for before the first tag (`dev-main` from Packagist) and after it (`~0.1.0`), how to get
  PHP 8.4 for PocketMine-MP and what a plugin prints on an older PHP, a `build.php` that makes a plugin phar, php-scoper
  settings for a shaded release, and how to install the DevTools plugin
  ([Getting started](docs/getting-started.md#6-run-it-on-a-server)). Every PHP listing there starts with `<?php` and
  `declare(strict_types=1);`, and the docs test checks that the pages show the tested files as they are.
- [SECURITY.md](SECURITY.md): report a vulnerability through GitHub private vulnerability reporting. A release that
  fixes data loss is flagged in this Changelog with `Data loss:` at the start of its entry
  ([Stability](docs/stability.md#security-reports-and-data-loss-fixes)).
- Compatibility: MySQL 8.0 and 9.x are tested (a matrix over `mysql:8.0`, `mysql:8.4` and `mysql:9.7` in CI), the
  `VALUES()` deprecation of MySQL 8.0.20 in `upsert()` is documented ([Operating on MySQL](docs/mysql.md#server-versions-80-84-9x-and-mariadb)),
  and the README says that stock PocketMine-MP is not tested.
- [Guarantees at a glance](docs/guarantees.md): one table with every guarantee of the Entities, Transactions, Errors and
  Several servers pages, whether it is guaranteed, where it is documented and which test proves it.
- The recipes of Transactions (the retry loop, the transfer and the locked spend), Errors (the lost-`COMMIT` transfer and
  the shutdown snippet) and Several servers (`findOrCreate` recovery) are real files in `tests/docs/snippets`, run by
  `DocsSnippetsTest` and analysed by PHPStan; the pages must show them as they are.
- [Compatibility](docs/compatibility.md) has no dates of its own any more: `ci.yml` and `tests/server/run.sh` are the
  source of truth for versions. [Stability](docs/stability.md#release-checklist) has a release checklist and a yank policy.
- The libasynql mapping covers the `*Raw` methods and `loadQuery()`.
- What to alert on in `getStats()` ([Observability](docs/observability.md#what-to-alert-on)), how many threads libdb
  starts ([Configuration](docs/configuration.md#threads)), and the latency of a real server
  ([Performance](docs/performance.md#what-the-table-does-not-include-the-latency-of-a-real-server)).
- `docs/reference.md` starts with a "How to use this page" note and a one-line index of the classes, and lists the shared
  query-builder methods (`select()`, `insert()`, ...) under `Database` and `Transaction`.
- [Stability](docs/stability.md), [Compatibility](docs/compatibility.md), the entity [guarantees](docs/entities.md#guarantees),
  one table of [error codes](docs/errors.md#error-codes-at-a-glance), the recipe for an outcome-unknown write, the
  [worst-case shutdown time](docs/errors.md#how-long-can-shutdown-take) and a worked libasynql
  [before/after plugin](docs/libasynql.md#a-worked-example-homes-before-and-after).
- A [documentation index](docs/README.md) (which page for whom, in which order), a fast-path checklist and a table of
  contents in [Getting started](docs/getting-started.md), a table of contents at the top of the API reference, and
  [Upgrading libdb](docs/stability.md#upgrading-libdb): reading the `Breaking:` entries, mixed versions on one database
  and rollback.
- [Where errors show up](docs/errors.md#where-a-bad-config-or-connection-shows-up): a bad config is thrown by
  `Database::create()`, a wrong password or an unreachable MySQL host by the first query, and what `onDisable` does with
  the exceptions of `close()`. The composer flag for a development PHP below 8.4 (`--ignore-platform-req=php`).
- The example plugin of Getting started has no demo code (`/coins add` and `/homes` are gone, `/homes` is a short snippet),
  and the README quick start loads `vendor/autoload.php` like every build must. The property magic of `Entity` is
  explained in its class description.

Running and operating
- SQLite and MySQL on worker threads, with an await-generator API. `Database::async($generator)->then($ok, $err)` for
  plugins that do not use await-generator.
- Transactions that commit or roll back automatically, pinned to one connection (`Database::transaction()`). SQLite
  takes the write lock when the transaction begins (`BEGIN IMMEDIATE`); MySQL uses the isolation level of the server.
- `DatabaseConfig::fromArray()` reads a libasynql-like config section. `DatabaseConfig::sqlite()` and `mysql()` build
  one in code, and `Database::createDirect()` opens a database in the current thread for tests and tools.
- Config keys: `worker-limit` (1 to 16), `queue-limit` (default 10000, top level), MySQL `connect-timeout` (5 s),
  `read-timeout` (60 s, deliberately above the 50 s `innodb_lock_wait_timeout` of MySQL, so that a lock wait ends as the transient error 1205 and not as a client timeout with an unknown outcome), `socket`, `ssl` (`MysqlSsl`), `init-commands` and `debug-log`. The type aliases `sqlite3`,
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
- A real-server test: the CI job "Real server (PocketMine)" (`tests/server/run.sh`) starts an Axolotl-PM server with
  `pmmpthread` and a test plugin that runs libdb on its worker threads (SQLite, and MySQL on three workers), the
  tick flush of entities, a transaction, `async()`, `named()` queries and 1000 changed entities, built as a quick
  phar, as a php-scoper shaded phar and from the plugin of the getting-started page. Its numbers are in
  [Performance](docs/performance.md#on-a-real-server-threaded).
- Worker threads find libdb when the plugin ships it in `vendor/`: `Database::create()` looks for the Composer
  autoloader that loads libdb and each `SqlWorker` loads it first. Before, the worker died with
  `Class "...\thread\JobCodec" not found` in a plugin phar with `vendor/` (quick phar and php-scoper build alike).

Behaviour worth knowing
- The statements that libdb builds itself (multi-row `INSERT`, grouped entity `UPDATE`, the lookup of rows whose
  `UPDATE` matched nothing) stay below the parameter limit of the database: 65535 on MySQL, 32766 on SQLite 3.32 and newer and 999 on
  SQLite 3.24 to 3.31, which libdb reads from `SQLite3::version()`. At most 30000 parameters per statement and 500 rows
  for an `INSERT`. Lists that you pass to `inList()` or `IN :ids` are not split.
- A failed flush does not lose work silently. After a temporary failure (lock timeout, deadlock, lost connection) new
  entities are queued again and changes are kept. The next try comes after 20 ticks, then 40, 80 and 100 ticks at most
  (5 seconds); a new change brings the next try forward, but never closer than one second to the failure. The batch is
  not split on a temporary failure.
- A rejected `INSERT` is dropped. A rejected `UPDATE` is reverted to the last saved values and reported with
  `EntityFlushException::getRevertedEntities()`; it never blocks later flushes or `close()`. An `INSERT` with unknown
  outcome is dropped and named. An `UPDATE` of an entity with `#[Counter]` or `#[Version]` whose outcome is unknown is not
  retried: the entity is reverted and named, and the change may have been applied
  ([Errors](docs/errors.md#an-unknown-outcome-for-counters-and-versions)).
- Using `$db` from the body of a `transaction()` (a query, a repository, `flush()` or `save()` that would wait for that
  transaction) throws a `LogicException` instead of hanging. Use the `Transaction` you were given. `$db->transaction()`
  inside a transaction body **always** throws a `LogicException`, also when another connection is free (it used to start
  a second, unrelated transaction on that connection). A plain query on `$db` that finds a free MySQL connection still
  runs, outside the transaction: that is documented as the hazard it is ([Transactions](docs/transactions.md)).
- The entity batch of a transaction is sent after the body returned and before `COMMIT`. If it fails, the transaction
  is rolled back and the exception (`EntityFlushException`, `StaleEntityException`, ...) is thrown from `transaction()`,
  not into the body; `transaction()` declares it with `@throws`. `close()` and `waitAll()` declare `@throws
  DatabaseException` (they rethrow whatever stopped the last flush), and the shutdown snippets catch it.
- There is no timeout for a whole transaction. What bounds one: `read-timeout` per statement, `innodb_lock_wait_timeout`
  per lock wait, the 5 s busy timeout on SQLite, and nothing for the time of the body between two statements
  ([Transactions](docs/transactions.md#how-long-can-a-transaction-last)).
- **TLS verifies the certificate.** `ssl: true` (and a map without `verify: false`) refuses a server whose certificate is
  not signed by a trusted authority or does not match the host. Trusted is the `ca` file, or without it the CA bundle of the
  system (the `openssl.cafile` / `openssl.capath` of php.ini, else the default locations of OpenSSL), and the driver is
  told with `MYSQLI_OPT_SSL_VERIFY_SERVER_CERT` as well as the connection flag. `verify: false` stays, documented as
  unsafe. A `ca` that is not a readable file fails the connection with a message that names `mysql.ssl.ca`, and the
  reason of a failed handshake ("certificate verify failed") is part of the `SqlException` message. Tested by unit tests
  and by the CI job "MySQL over TLS" ([Configuration](docs/configuration.md#tls-to-mysql)).
- After `Database::close()`, sending a query, persisting, saving or changing an entity throws `DatabaseClosedException`.
  Work that was waiting at close fails with the same exception.
- A MySQL connection that was idle for more than 10 seconds is probed with `DO 1` before the next statement and replaced
  silently if the probe finds it dead. After error 2006 or 4031 libdb runs a statement again **once, only if it is a
  `SELECT` outside a transaction**. Any other statement and a lost `COMMIT` fail with `isOutcomeUnknown()`, like error
  2013, instead of risking a double write. A 2006 after `read-timeout` is treated as 2013. There is no setting to turn
  this off. The transient MySQL errors are 1040, 1053, 1205, 1213, 2002, 2003, 2006, 3024 and 4031, and 2013 unless the
  outcome is unknown.
- A generated index name (`idx_<table>_<columns>`, `uq_...`) longer than 64 characters, the limit of MySQL, is cut to its
  first 55 characters plus `_` and 8 hex digits of its SHA-1 (see [errors](docs/errors.md#error-codes-at-a-glance)).
- `DatabaseConfig::sqlite()` has no `$workers` argument: SQLite always uses one connection. SQLite connections use
  `temp_store = MEMORY` and a 16 MB page cache; a database **file** also uses WAL with `synchronous = NORMAL` (a
  `:memory:` database has no WAL).
- A queue limit never rejects `COMMIT`, `ROLLBACK` or other queries of a transaction. On MySQL, a deadlock (1213) or a
  lost connection inside `transaction()` poisons the transaction: later statements and `COMMIT` fail instead of running
  in autocommit.
- A crashed worker thread fails its running queries at once and is replaced (a few times; a worker that ran without
  trouble for ten minutes gets its restarts back). A throwing callback does not stop the delivery of other results, and a
  malformed job does not kill a worker. `close()` fails queries and transactions that wait for a connection.
- Raw SQL: `?` inside quotes and comments is not a placeholder (also in `Op::raw`), MySQL `#` comments and `--`
  comments are understood, and `raw()` says which parameter style it expected.
- `DatabaseConfig` rejects a missing `database:` section, a numeric YAML password, a `worker-limit` outside 1 to 16 and
  a SQLite path that leaves the data folder, with a clear message. `Database::create()` logs a warning for a key it does
  not know (a typo such as `worker-limt`). The password is hidden from `var_dump()` and not chained into connection
  errors. `SqlException` messages contain an excerpt of the SQL.
- `migrate()` rejects a step name that is empty or longer than 64 characters with an `InvalidArgumentException`.
- `DatabaseStats` has no field for rejected UPDATEs: they are reverted, not kept.
