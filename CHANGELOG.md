# Changelog

## Unreleased

### ✨ Features
- Typed table objects (`Table`, `Column`) with `integer`, `long`, `float`, `double`, `bool`, `varchar`, `text`, `blob`, `json` and `enum` columns, defaults, nullable columns, unique, primary and composite keys, indexes and foreign keys
- Query DSL: `select` (where, joins, group by, having, order by, limit, distinct, `count()`, `exists()`), `insert`, `update`, `delete`, `upsert` and `batchInsert`, with typed results through `ResultRow::get()`
- Expressions: comparisons, `between`, `inList`, `like`, null checks, arithmetic, `Op::and/or/not`, `Op::excluded`, and the aggregates `count`, `sum`, `avg`, `min` and `max`
- Raw SQL with `?` and `:name` parameters and per-dialect SQL maps
- SQLite and MySQL on worker threads, with an await-generator API and `SqlException` that carries the failed SQL
- Transactions that commit or roll back automatically, pinned to one connection through `Transaction`
- `createMissing()` to create tables and indexes, and `migrate()` for versioned schema changes
- libasynql-like config section through `DatabaseConfig::fromArray()`, plus `Database::createDirect()` for tests and tools
