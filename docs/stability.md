# Stability and versioning

**What you will learn:** what libdb promises to keep working between versions: the PHP API, the data that libdb writes
into your database, and the process of deprecating something. This is the one place for the policy: the
[README](../README.md#stability) and the [Changelog](../CHANGELOG.md) link here.

## Versions

libdb follows [semantic versioning](https://semver.org/) with one change for as long as it is **pre-1.0**: a minor version
(`0.x` to `0.y`) may contain breaking changes, a patch version (`0.x.y` to `0.x.z`) only fixes bugs. In `composer.json`
use a tilde constraint (`~0.1.0`) to receive patches only. From 1.0 on, breaking changes happen in major versions only.

The [Changelog](../CHANGELOG.md) lists every breaking change under "Changed" with a `Breaking:` prefix, and every
deprecation under "Deprecated". Nothing is released that is not in it. The first release has not been tagged yet: until it
is, everything is listed under "Unreleased".

## The public API

These are covered by the policy. Everything else may change in any release.

| Package | Public |
|---------|--------|
| `kim\present\libdb` | `Database` (its methods that are not tagged `@internal`), `Transaction`, `DatabaseConfig`, `MysqlSsl`, `DatabaseStats`, `Async`, `SqlException`, and the other exceptions |
| `kim\present\libdb\entity` | `Entity`, `EntityRepository`, `EntityQuery`, `EntityFlushException` and the other exceptions, and the attributes of `entity\attribute` |
| `kim\present\libdb\schema` | `Table`, `Column`, `SchemaInspector`, and the column types you build through `Column` |
| `kim\present\libdb\query` and `expr` | the query builders, `RawQuery`, `ResultRow`, `Op`, `Expression`, `OrderBy` |

**Not public**, whatever the visibility says: classes and methods tagged `@internal`, and the packages `driver`,
`thread`, `dialect`, `psf` and `migration`. This includes the engine classes of the `entity` package (store, context, flush
scheduler, state) and `Telemetry`. The `Database` methods `getDialect()`, `run()` and `runBatch()` are `public` only so
that libdb's own classes can call them; they are tagged `@internal` and not covered. `Database::migrate()` is public even
though `Migrator`, the class behind it, is not. [The API reference](reference.md) lists exactly what is public.

What the policy covers for a public method: its name, parameters and their types, the types that it returns or
throws, and the behaviour that its docblock and these docs describe, including the guarantees on
[Entities](entities.md#guarantees) and [Transactions](transactions.md#guarantees). Messages of exceptions are for people:
do not parse them (use `getErrorCode()`, `isTransient()` and the other methods).

## What libdb writes into your database

A new version of libdb must be able to read what an older one wrote, so these formats are as stable as the PHP API. A
change to one of them is a breaking change and is announced in the Changelog with the steps to migrate.

| Format | Contract |
|--------|----------|
| Table and column names of entities | `#[TableName]`, or the class name in snake case; the property name, or `#[ColumnName]` |
| Type mapping | the tables in [Entities](entities.md#types): `int` as `INTEGER` / `INT`, `#[Long]` as `BIGINT`, `float` as `REAL` / `DOUBLE`, `bool` as 0 and 1, an array as JSON text, an enum as its value, `DateTimeImmutable` as unix **milliseconds** in a `BIGINT` |
| Text collation | case-sensitive on both databases (MySQL `utf8mb4_bin`), `#[CaseInsensitive]` as `NOCASE` / `utf8mb4_unicode_ci`. Existing tables are never altered |
| Indexes | `idx_<table>_<columns>` and, for unique ones, `uq_<table>_<columns>` (columns joined by `_`). The group name of `#[Index("group")]` is only used to collect the columns, it is not part of the index name |
| `libdb_migrations` | the table that `migrate()` keeps: `name` `VARCHAR(64)`, `version` `INT` (`INTEGER` on SQLite), `applied_at` the unix time **in seconds**, primary key `(name, version)`. It is created on the first `migrate()` |
| Query files (PSF) | the libasynql-compatible syntax that `loadQueries()` reads: `-- #!` dialect header, `-- #{` groups, `-- #&` separators, typed `:variables`. What is accepted today stays accepted. A file that was rejected may be accepted later, never the other way round |
| SQLite file | opened in WAL mode (the mode stays in the file). libdb adds no tables of its own besides `libdb_migrations` |
| Config keys | every key of [Configuration](configuration.md): a key is not removed or renamed without a deprecation, and a default does not change within a minor version unless the Changelog says so |

Not covered: the SQL text that libdb sends (a statement may be shaped differently in the next release), the order of
columns in a table that libdb creates, and the exact wording of log lines and exception messages.

## Deprecation

A feature that is going away is first marked `@deprecated` in its docblock (with what to use instead) and listed under
"Deprecated" in the Changelog. It keeps working for **at least one minor version** before it is removed, and the removal
is listed as breaking. While pre-1.0 a security or data-loss fix may shorten this, and then the Changelog says why.

## Next

- Which PHP, server and database versions are tested: [Compatibility](compatibility.md)
- What changed: [Changelog](../CHANGELOG.md)
