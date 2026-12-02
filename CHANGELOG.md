# Changelog

## Unreleased

### ✨ Features
- DAO-first entities: write one class with typed public properties and attributes (`#[Table]`, `#[Id]`, `#[AutoIncrement]`, `#[Column]`, `#[Varchar]`, `#[Text]`, `#[Blob]`, `#[Long]`, `#[Json]`, `#[Unique]`, `#[Index]`, `#[UniqueIndex]`, `#[Transient]`) and libdb derives the table. `Database::entities()` / `Transaction::entities()` give an `EntityRepository` with `createTable`, `findById` (answered from memory when loaded), `findBy`, `findOneBy`, `findAll`, `count`, `persist`, `add`, `save`, `remove`, `refresh`, `flush`, `column`, `query` and `wrapRows`. Assigned properties and appended array items are tracked, and every change and new row of a tick is sent in one `runBatch` (changed columns only, multi-row `INSERT` for rows of the same shape, ids filled in). A rejected row does not block the rest of the batch. `waitAll()` and `close()` flush first, and transaction entities are flushed before `COMMIT`
- Typed table objects (`Table`, `Column`) with `integer`, `long`, `float`, `double`, `bool`, `varchar`, `text`, `blob`, `json` and `enum` columns, defaults, nullable columns, unique, primary and composite keys, indexes and foreign keys
- Query DSL: `select` (where, joins, group by, having, order by, limit, distinct, `count()`, `exists()`), `insert`, `update`, `delete`, `upsert` and `batchInsert`, with typed results through `ResultRow::get()`
- Expressions: comparisons, `between`, `inList`, `like`, null checks, arithmetic, `Op::and/or/not`, `Op::excluded`, and the aggregates `count`, `sum`, `avg`, `min` and `max`
- Raw SQL with `?` and `:name` parameters and per-dialect SQL maps
- SQLite and MySQL on worker threads, with an await-generator API and `SqlException` that carries the failed SQL
- Transactions that commit or roll back automatically, pinned to one connection through `Transaction`
- `createMissing()` to create tables and indexes, and `migrate()` for versioned schema changes
- libasynql-like config section through `DatabaseConfig::fromArray()`, plus `Database::createDirect()` for tests and tools
