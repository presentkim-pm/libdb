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
is, everything is listed under "0.1.0 (unreleased)", and a `~0.1.0` constraint finds nothing. Until `0.1.0` exists, require
`dev-main` (see [Getting started](getting-started.md#step-0-require-libdb-before-and-after-the-first-release)) and switch
to `~0.1.0` once it is tagged.

## The public API

These are covered by the policy. Everything else may change in any release.

| Package | Public classes |
|---------|----------------|
| `kim\present\libdb` | `Async`; `Database` (its methods that are not tagged `@internal`); `DatabaseConfig`; `DatabaseStats`; `DialectType` (an enum: a new case is not a breaking change, see below); `MysqlSsl`; `QueryRunner` (the interface that Database and Transaction implement, so that you can accept either one, for example in `RawQuery::using()`; do not implement it yourself, its methods are `@internal` and libdb may add to them); `Transaction`; `SqlException` (its getters and `is...()` methods; its constructor and the `fromSqlite()`, `fromMysql()` and `workerUnavailable()` factories are `@internal`: only libdb's drivers create it); the other exceptions `DatabaseException`, `DatabaseClosedException` and `SchemaMismatchException` |
| `kim\present\libdb\entity` | `Entity`, `EntityRepository`, `EntityQuery`; the exceptions `EntityFlushException`, `EntityRowMissingException` and `StaleEntityException` |
| `kim\present\libdb\entity\attribute` | `AutoIncrement`, `Blob`, `CaseInsensitive`, `ColumnName`, `Counter`, `Id`, `Index`, `Json`, `Long`, `TableName`, `Text`, `Transient`, `Unique`, `UniqueIndex`, `Varchar`, `Version` |
| `kim\present\libdb\schema` | `Column`, `ReferenceOption`, `SchemaInspector`, `Table` |
| `kim\present\libdb\query` | `BatchInsertQuery`, `DeleteQuery`, `InsertQuery`, `InsertRow`, `QueryBuilderTrait`, `RawQuery`, `ResultRow`, `SelectQuery`, `UpdateQuery`, `UpsertQuery` |
| `kim\present\libdb\expr` | `Expression`, `Op`, `OrderBy` |

A test (`ApiReferenceTest`) compares the class names in this table with the generated [reference](reference.md), so a
class that becomes public (or stops being public) fails the build until this table is updated.

**Not public**, whatever the visibility says: classes and methods tagged `@internal`, and the packages `driver`,
`thread`, `dialect`, `psf` and `migration`. This includes the engine classes of the `entity` package (store, context, flush
scheduler, state) and `Telemetry`. The `Database` methods `getDialect()`, `run()` and `runBatch()` are `public` only so
that libdb's own classes can call them; they are tagged `@internal` and not covered. `Database::migrate()` is public even
though `Migrator`, the class behind it, is not. [The API reference](reference.md) lists exactly what is public.

What the policy covers for a public method: its name, parameters and their types, the types that it returns or
throws, and the behaviour that its docblock and these docs describe, including the guarantees on
[Entities](entities.md#guarantees) and [Transactions](transactions.md#guarantees). Messages of exceptions are for people:
do not parse them (use `getErrorCode()`, `isTransient()` and the other methods).

A public class can have members that are not for you. They carry `@internal` in their docblock, so they are **not**
listed in [the API reference](reference.md) and not covered. The reference is generated from the docblocks and CI fails
when it is out of date, so the list of what is public and the reference cannot disagree.

### Since when

Everything that has no `@since` tag in its docblock exists **since 0.1.0**, the first release. A method, class or
attribute that is added later carries `@since <version>`, so you can tell from the reference what a version you must
support has.

### What is not a breaking change

These can happen in any release, a minor one at least, and your code must allow for them:

- a **new exception subclass**: a call that threw `SqlException` may throw a more specific subclass of it, and a new
  subclass of `DatabaseException` may be added. Catch the types that [Errors](errors.md#the-hierarchy) lists (in
  practice `DatabaseException`), never "exactly this class";
- a **new case in an enum** that libdb returns or accepts: use `default` in a `match` over it;
- a **new method, parameter with a default, constant or attribute**;
- a new exception **message**, a new log line, a new internal table or index name that is not listed under "What libdb
  writes" below.

## What libdb writes into your database

A new version of libdb must be able to read what an older one wrote, so these formats are as stable as the PHP API. A
change to one of them is a breaking change and is announced in the Changelog with the steps to migrate.

| Format | Contract |
|--------|----------|
| Table and column names of entities | `#[TableName]`, or the class name in snake case; the property name, or `#[ColumnName]` |
| Type mapping | the tables in [Entities](entities.md#types): `int` as `INTEGER` / `INT`, `#[Long]` as `BIGINT`, `float` as `REAL` / `DOUBLE`, `bool` as 0 and 1, an array as JSON text, an enum as its value, `DateTimeImmutable` as unix **milliseconds** in a `BIGINT` |
| Text collation | case-sensitive on both databases (MySQL `utf8mb4_bin`), `#[CaseInsensitive]` as `NOCASE` / `utf8mb4_unicode_ci`. Existing tables are never altered |
| Indexes | `idx_<table>_<columns>` and, for unique ones, `uq_<table>_<columns>` (columns joined by `_`). A name longer than 64 characters (MySQL's limit) is cut to its first 55 characters plus `_` and the first 8 hex digits of its SHA-1, on both databases. The group name of `#[Index("group")]` is only used to collect the columns, it is not part of the index name |
| `libdb_migrations` | the table that `migrate()` keeps: `name` `VARCHAR(64)`, `version` `INT` (`INTEGER` on SQLite), `applied_at` the unix time **in seconds**, primary key `(name, version)`. It is created on the first `migrate()` |
| Query files (PSF) | the libasynql-compatible syntax that `loadQueries()` reads: `-- #!` dialect header, `-- #{` groups, `-- #&` separators, typed `:variables`. What is accepted today stays accepted. A file that was rejected may be accepted later, never the other way round |
| SQLite file | opened in WAL mode (the mode stays in the file). libdb adds no tables of its own besides `libdb_migrations` |
| Config keys | every key of [Configuration](configuration.md): a key is not removed or renamed without a deprecation. A default **never** changes in a patch version, and in a minor version only with a `Breaking:` entry in the Changelog |

Not covered: the SQL text that libdb sends (a statement may be shaped differently in the next release), the order of
columns in a table that libdb creates, and the exact wording of log lines and exception messages.

## Support window

Fixes go into the **latest minor version only** (`0.x` while pre-1.0): when `0.3.0` is out, a bug that is found in
`0.2.4` is fixed in `0.3.1`, and `0.2` gets no release. Security and data-loss fixes may also be released for the previous minor when
the upgrade is not trivial; the Changelog says so.

### Security reports and data-loss fixes

- **Report a vulnerability privately**, not in a public issue: see [SECURITY.md](../SECURITY.md) (GitHub private
  vulnerability reporting on the repository). A fix is released as a patch version and announced as a GitHub security
  advisory and in the Changelog.
- **A release that fixes data loss is flagged in the [Changelog](../CHANGELOG.md).** The entry carries the marker
  **`Data loss:`** at its start and says which versions are affected, what was lost or could be lost, and what to do
  (for example "read the rows again", or a migration step). The marker is used for bugs that lose or corrupt data that
  libdb accepted (a write that was reported as saved and was not, a change that was applied twice, a migration that
  damages a table), not for every crash. Such a fix is a patch release, and the previous minor gets it too when the
  upgrade is not trivial, as for security fixes. Watch the Changelog (or the releases of the repository) before you
  update, and search it for `Data loss:` when you decide how fast to upgrade.

From 1.0 on, the latest minor of the **current and the previous major**
are supported, and the end of support of a major is announced in the Changelog one minor version ahead.

## Platform versions

The minimum PHP, PocketMine-MP, SQLite or MySQL version, and dropping a database such as MariaDB, are part of the
contract (see [Compatibility](compatibility.md)):

- raising a minimum, dropping a platform or changing the worker model is a **minor** version while pre-1.0 and a **major**
  one from 1.0 on, and always has a `Breaking:` entry in the Changelog that names the old and the new minimum;
- a patch version never raises a minimum;
- a version that is **added** to the tested ones (PHP 8.6, a new MySQL) is not a change of the contract.

## Deprecation

A feature that is going away is first marked `@deprecated` in its docblock (with what to use instead) and listed under
"Deprecated" in the Changelog. It keeps working for **at least one minor version** before it is removed, and the removal
is listed as breaking. While pre-1.0 a security or data-loss fix may shorten this, and then the Changelog says why.

## Next

- Which PHP, server and database versions are tested: [Compatibility](compatibility.md)
- What changed: [Changelog](../CHANGELOG.md)
