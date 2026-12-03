# Changelog

## Unreleased

### ✨ Features
- DAO-first entities: write one class with typed public properties and attributes (`#[TableName]`, `#[Id]`, `#[AutoIncrement]`, `#[ColumnName]`, `#[Varchar]`, `#[Text]`, `#[Blob]`, `#[Long]`, `#[Json]`, `#[Unique]`, `#[Index]`, `#[UniqueIndex]`, `#[Transient]`) and libdb derives the table. `Database::entities()` / `Transaction::entities()` give an `EntityRepository` with `createTable`, `findById` (answered from memory when loaded), `findBy`, `findOneBy`, `findAll`, `count`, `persist`, `add`, `save`, `remove`, `refresh`, `flush`, `column` and `where` (an `EntityQuery`). Assigned properties and appended array items are tracked, and every change and new row of a tick is sent in one `runBatch` (changed columns only, multi-row `INSERT` for rows of the same shape, ids filled in). A rejected row does not block the rest of the batch. `waitAll()` and `close()` flush first, and transaction entities are flushed before `COMMIT`
- Typed table objects (`Table`, `Column`) with `integer`, `long`, `float`, `double`, `bool`, `varchar`, `text`, `blob`, `json` and `enum` columns, defaults, nullable columns, unique, primary and composite keys, indexes and foreign keys
- Query DSL: `select` (where, joins, group by, having, order by, limit, distinct, `count()`, `exists()`), `insert`, `update`, `delete`, `upsert` and `batchInsert`, with typed results through `ResultRow::get()`
- Expressions: comparisons, `between`, `inList`, `like`, null checks, arithmetic, `Op::and/or/not`, `Op::excluded`, and the aggregates `count`, `sum`, `avg`, `min` and `max`
- Raw SQL with `?` and `:name` parameters and per-dialect SQL maps
- SQLite and MySQL on worker threads, with an await-generator API and `SqlException` that carries the failed SQL
- Transactions that commit or roll back automatically, pinned to one connection through `Transaction`
- `createMissing()` to create tables and indexes, and `migrate()` for versioned schema changes
- libasynql-like config section through `DatabaseConfig::fromArray()`, plus `Database::createDirect()` for tests and tools
- Entities: `Entity::onLoad()` hook after a row is loaded or refreshed; `EntityRepository::isManaged()`, `isPersisted()`, `findOrCreate()`, `deleteBy()` and `evict()`; `EntityFlushException`
- `DatabaseException`, the abstract base of every failure libdb reports (`SqlException`, `EntityFlushException`, `DatabaseClosedException`, `SchemaMismatchException`); "the database is closed" is one type, `DatabaseClosedException`, for work queued at close and work sent after it; `SqlException::isUniqueViolation()`
- Schema check: `createMissing()` compares the columns of an existing table with the definition and throws `SchemaMismatchException` (missing and unknown columns, with a hint); `SchemaInspector::columns()`, `check()` and `addMissingColumns()` (nullable or defaulted columns only)
- Text columns are case-sensitive on both databases (MySQL `utf8mb4_bin` instead of the server default); `Column::caseInsensitive()` gives SQLite `NOCASE` / MySQL `utf8mb4_unicode_ci`
- Queries: `execute()` returns the affected rows on every builder and on `RawQuery`; `insertId()` on `insert()` and `raw()` returns the generated id (renamed from `RawQuery::insert()`, and `InsertQuery::execute()` no longer returns the id); `fetchValue()` on `select()` and `raw()`
- DSL values are typed `V of T` and a value of the wrong type throws an `InvalidArgumentException` that names `table.column` (`Column` is invariant now, so PHPStan rejects `set($coins, "abc")`; `Column<covariant mixed>` accepts any column)
- Raw SQL: a list as the value of a parameter expands to `(?, ?, ?)` (`IN :ids`), an empty list to `(NULL)`
- Config: MySQL `connect-timeout` (5 s) and `read-timeout` (30 s), `socket`, `ssl` (`MysqlSsl`), `init-commands`, `debug-log`; the type aliases `sqlite3`, `sq3` and `mysqli`; `DatabaseConfig::sqlite()` lost its unused `$workers` argument
- Observability: `Database::getStats()` (`DatabaseStats`), `onSlowQuery()`, `onError()`, rate-limited error logs, an SQL excerpt in `SqlException` messages (`getDriverMessage()` is the message alone), and a query log with `debug-log: true`
- `Database::async($generator)->then($ok, $err)` for plugins without await-generator, typed for PHPStan
- libasynql query files: `Database::loadQueries()`, `named()` and `namedBatch()` read `-- #{` groups, `-- #&` separators and typed `:variables` (`string`, `int`, `float`, `bool`, `list:`, `?`)

- Entities, round 3: `#[Version]` (optimistic lock, `StaleEntityException`), `#[Counter]` (delta updates), `#[CaseInsensitive]`, `DateTimeImmutable` properties (BIGINT milliseconds), `findById($id, fresh: true)`, `invalidate()`, `invalidateAll()`, `discardChanges()`, `evict($entity, force: true)` (returns `false` when a finder handed the object out since the last save, which makes the join/quit recipe safe), `createTable()` checks the schema, `addMissingColumns()`, typed `$orderBy` (`array<string, 'ASC'|'DESC'>`), `EntityRowMissingException`
- Entity writes are eager (D1): `persist/add/save/remove/deleteBy` act when called and the generator only waits; `save()` of a new entity inserts it; a rejected `UPDATE` is reverted to the last saved values and reported (`getRevertedEntities()`, renamed from `getRetained()`) instead of staying unsaved, and never blocks later flushes or `close()`; an `UPDATE` that matches no row reports `getMissingEntities()` / `getStaleEntities()`; `DatabaseStats::$stuckEntities` is always 0 now

### 🐛 Fixes
- Entities: the queues of a transaction and of the database no longer mix (a transient failure of a write of an entity that moved to a transaction went back to the wrong store), a rollback restores a state that late results of earlier writes have been applied to, a failing waiter no longer breaks the coroutine that hands over a lock or slot, a transaction waits for the writes queued before it, a transaction finder never returns a plain object for an entity the database still has queued, `deleteBy` detaches before sending and undoes only if its own DELETE fails, `remove()` and `deleteBy()` inside a transaction enlist the entity, and the ghost objects of a deleted row are detached on commit and rollback
- A queue limit no longer rejects `COMMIT` / `ROLLBACK` or other queries of a transaction, which left a transaction open on a pooled connection
- MySQL: a deadlock (1213) inside `transaction()` poisons the transaction like a lost connection: later statements and `COMMIT` fail instead of running in autocommit (the README no longer says the batch is rolled back to where it started)
- MySQL: 1040, 1053, 2003, 3024 and 4031 count as transient; 4031 reconnects like 2006
- Using `$db` (a repository, finder, `flush()` or `save()`) from the body of a transaction when it would wait for that transaction now throws a `LogicException` before it waits for the entity lock, instead of deadlocking on SQLite; the queued entities are kept
- An internal error (such as that `LogicException`) is no longer treated as a rejected write: queued INSERTs are no longer dropped and UPDATEs no longer stick; they are sent again
- A transaction that commits an entity while an older flush of the database is in flight or queued is no longer overwritten by it: the committed value is sent again after that flush
- `save()`, `remove()` and `refresh()` of an entity that a running transaction uses wait for the transaction (and throw from a transaction body); changes by other code to such an entity belong to the transaction and are documented as such
- After a temporary failure, new changes no longer wait the whole backoff (at most one second after the failure); the backoff is capped at 5 seconds
- `save()` / `add()` keep the entity queued on a temporary error and say it will be retried; the batch is not split
- A restarted worker gets its restarts back after running for ten minutes
- MySQL: a connection lost inside a transaction poisons it; later statements and `COMMIT` fail instead of running outside the transaction
- `raw()` says which style it expected when the parameters are a map for `?` or a list for `:name`
- `Transaction` no longer has public internal methods; they moved to the internal `TransactionSession`
- Faster `collectUpdates` (cached column types, no sort callback, one key per shape) and no JSON check when the same array is assigned again
- `SqlException` now carries `getErrorCode()`, `isTransient()` and `isOutcomeUnknown()`; the drivers classify SQLite BUSY/LOCKED and MySQL 1205, 1213, 2006, 2013 and 2002
- MySQL reconnects and retries only on error 2006 outside a transaction; a connection lost mid-statement (2013, a lost COMMIT) reports "outcome unknown" instead of risking a double apply
- A crashed worker thread fails its running queries at once, is replaced (bounded), and no longer leaves transactions, `waitAll()` or the flush stuck; a throwing callback no longer stops the delivery of the other results; a malformed job no longer kills the worker
- `close()` fails queries and transactions that wait for a slot instead of leaving them hanging, and releasing a slot after close is safe
- Using `$db` inside a `transaction()` body throws a `LogicException` instead of hanging
- `DatabaseConfig`: missing `database:` section, a numeric YAML password, `worker-limit` outside 1 to 16 and a SQLite path that escapes the data folder are rejected with a clear message; the password is hidden from `var_dump()` and not chained into connection errors
- Raw SQL: `?` inside quotes and comments is no longer counted as a placeholder (`Op::raw` too), MySQL `#` comments and `--` followed by a space are understood, and `--` without a space stays an operator on MySQL
- SQLite: `synchronous = NORMAL` under WAL, `temp_store = MEMORY`, 16 MB page cache
- Entities: a failed flush no longer loses work silently. A temporary failure (lock timeout, deadlock, lost connection) queues new entities again and keeps changes, and flushes again after 20 ticks, doubling up to 400, without splitting the batch (so no busy timeout per statement). A rejected `INSERT` is dropped, a rejected `UPDATE` stays unsaved until an explicit flush or save, an `INSERT` with unknown outcome is dropped and named. Every failure is reported by an `EntityFlushException` that names the entities, and `close()` throws it for what could not be saved
- Entities: finders (`findBy`, `findOneBy`, `findAll`, `count`, a `findById` miss, `refresh`, the `query()` of a repository) wait for the writes in flight, so they see your own changes with several MySQL connections; an object is never created twice for a row that is being inserted; `save()` and `remove()` of an entity whose INSERT is on its way wait for it instead of throwing; an entity is still managed if its generated id could be read
- Entities: `$tx->entities()` shares the objects of `$db->entities()`, so a stale copy no longer overwrites a committed change. A rolled back transaction restores the values of the entities it touched; the "detached after the transaction" rule is gone
- Entities: `$r = &$entity->coins; $r = 999;` no longer bypasses change tracking (scalars are read as copies); a detached entity returns copies of its arrays; persisting one object into two repositories throws; after `Database::close()` persisting, saving or changing an entity throws `LogicException("The database is closed")`
- Entities: clear errors for a class that is not an `Entity`, an id of the wrong type and a criterion on an unknown property
- Entities: the UPDATE, by-id SELECT and INSERT SQL is built once per shape and reused, rows are hydrated without per-property lookups, and an array property is compared with its snapshot only when it was handed out since the last flush; on MySQL rows that changed the same columns share one `UPDATE ... CASE`
- Entities: the bookkeeping moved out of the object (`libdbState()` / `libdbAttach()` are gone), so an entity has no public helper that could clash with your own members

### ✨ Features (runtime)
- `queue-limit` config key (default 10000) and `DatabaseConfig::MAX_WORKERS`
- `Expression::like($pattern, escape: "\\")` and `Op::escapeLike()` to match user text literally
