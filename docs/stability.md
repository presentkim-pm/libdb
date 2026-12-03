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
| `kim\present\libdb` | `Async`; `Database` (its methods that are not tagged `@internal`); `DatabaseConfig`; `DatabaseStats`; `DialectType` (an enum: a new case is not a breaking change, see below); `MysqlSsl`; `QueryResult` (what `namedBatch()` returns, one per statement: read its properties, never create it; its constructor is `@internal`); `QueryRunner` (the interface that Database and Transaction implement, so that you can accept either one, for example in `RawQuery::using()`; do not implement it yourself, its methods are `@internal` and libdb may add to them); `Transaction`; `SqlException` (its getters and `is...()` methods; its constructor and the `fromSqlite()`, `fromMysql()` and `workerUnavailable()` factories are `@internal`: only libdb's drivers create it); the other exceptions `DatabaseException`, `DatabaseClosedException`, `MigrationLockException` and `SchemaMismatchException` |
| `kim\present\libdb\entity` | `Entity` (the property magic `__get()`, `__set()`, `__isset()` and `__unset()` is `@internal` and explained in the class description; `__clone()` throws for a managed entity), `EntityRepository`, `EntityQuery`; the exceptions `EntityFlushException`, `EntityRowMissingException` and `StaleEntityException` |
| `kim\present\libdb\entity\attribute` | `AutoIncrement`, `Blob`, `CaseInsensitive`, `ColumnName`, `Counter`, `Id`, `Index`, `Json`, `Long`, `TableName`, `Text`, `Transient`, `Unique`, `UniqueIndex`, `Varchar`, `Version` |
| `kim\present\libdb\schema` | `Column`, `ReferenceOption`, `SchemaInspector`, `Table` |
| `kim\present\libdb\query` | `BatchInsertQuery`, `DeleteQuery`, `InsertQuery`, `InsertRow`, `QueryBuilderTrait`, `RawQuery`, `ResultRow`, `SelectQuery`, `UpdateQuery`, `UpsertQuery` |
| `kim\present\libdb\expr` | `Expression`, `Op`, `OrderBy` |

A test (`ApiReferenceTest`) compares the class names in this table with the generated [reference](reference.md), so a
class that becomes public (or stops being public) fails the build until this table is updated.

**Not public**, whatever the visibility says: classes and methods tagged `@internal`, and the packages `driver`,
`thread`, `dialect`, `psf` and `migration`. The `schema\type` classes (`ColumnType` and its subclasses) are internal too: `Table::column()` is protected API for table classes and takes one, but you create columns with `integer()`, `varchar()` and the other `Table` methods. This includes the engine classes of the `entity` package (store, context, flush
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
| Text collation | case-sensitive on both databases (MySQL `utf8mb4_bin`), `#[CaseInsensitive]` as `NOCASE` / `utf8mb4_unicode_ci`. Existing tables are never altered. The only table that libdb creates itself, `libdb_migrations`, follows the same rule (next row) |
| Indexes | `idx_<table>_<columns>` and, for unique ones, `uq_<table>_<columns>` (columns joined by `_`). A name longer than 64 characters (MySQL's limit) is cut to its first 55 characters plus `_` and the first 8 hex digits of its SHA-1, on both databases. The group name of `#[Index("group")]` is only used to collect the columns, it is not part of the index name. Example: the 72 characters of `idx_player_inventory_snapshot_history_last_modified_timestamp_in_seconds` become `idx_player_inventory_snapshot_history_last_modified_tim_fe7a3822` (55 characters of the name, `_`, 8 hex digits of the SHA-1 of the whole name; `CompileTest` pins this example) |
| `libdb_migrations` | the table that `migrate()` keeps: `name` `VARCHAR(64)` with the **case-sensitive collation** `utf8mb4_bin` on MySQL (`BINARY`, the default, on SQLite), so the migration names `Homes` and `homes` are two different owners on both databases, `version` `INT` (`INTEGER` on SQLite), `applied_at` the unix time **in seconds** (`BIGINT` on MySQL, `INTEGER` on SQLite), primary key `(name, version)`. It is created on the first `migrate()` |
| Query files (PSF) | the libasynql-compatible syntax that `loadQueries()` reads: `-- #!` dialect header, `-- #{` groups, `-- #&` separators, typed `:variables`. What is accepted today stays accepted. A file that was rejected may be accepted later, never the other way round |
| Migration lock | on MySQL, `migrate()` holds the named lock `libdb_migrate_<schema>_<name>`, or `libdb_migrate_` and 40 hex digits of a SHA-1 when that is longer than 64 characters. Servers of different libdb versions must agree on the name to exclude each other, so it is part of the contract |
| SQLite file | opened in WAL mode (the mode stays in the file). libdb adds no tables of its own besides `libdb_migrations`. On MySQL the same holds: `libdb_migrations` is the only table libdb creates by itself; the migration lock is a named lock of the server (`GET_LOCK`), not a table |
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

- **"Minimum" means the tested floor, not the Composer constraint.** For PocketMine-MP the floor is axolotl-pm 5.51; the
  constraint in `composer.json` is `pocketmine/pocketmine-mp ^5.0` on purpose and Composer enforces nothing above it, so a
  PocketMine-MP 5.0 to 5.50 installs without a complaint and is simply not tested. Raising the floor (5.51 to 5.60) is
  announced in the same way as any other minimum, with a `Breaking:` entry in the Changelog, even though `composer.json`
  does not change: the Changelog is the only notice. The PHP floor is enforced (`php ^8.4`);
- raising a minimum, dropping a platform or changing the worker model is a **minor** version while pre-1.0 and a **major**
  one from 1.0 on, and always has a `Breaking:` entry in the Changelog that names the old and the new minimum;
- a patch version never raises a minimum;
- a version that is **added** to the tested ones (PHP 8.6, a new MySQL) is not a change of the contract.

## Deprecation

A feature that is going away is first marked `@deprecated` in its docblock (with what to use instead) and listed under
"Deprecated" in the Changelog. It keeps working for **at least one minor version** before it is removed, and the removal
is listed as breaking. While pre-1.0 a security or data-loss fix may shorten this, and then the Changelog says why.

## Upgrading libdb

libdb is a library inside your plugin, so "upgrading libdb" means: change the constraint in your `composer.json`, run
`composer update presentkim/libdb`, rebuild the phar and replace the plugin on the server. The steps, in order:

1. **Read the Changelog from your version to the new one.** Search it for `Breaking:` (an incompatible change of the PHP API,
   a data format, a default or a minimum version, listed under "Changed"), for `Deprecated` (something that still works but
   will go) and for `Data loss:` (a fix that matters to you even if you do not upgrade for anything else). An entry
   that says nothing about your code needs no action.
2. **A patch version** (`0.1.2` to `0.1.3`, what a `~0.1.0` constraint gives you): only bug fixes, no format and no default
   changes. Update, rebuild, deploy.
3. **A minor version** (`0.1.x` to `0.2.0`, pre-1.0; a major one from 1.0 on): change the constraint
   (`~0.1.0` to `~0.2.0`), read every `Breaking:` entry between the versions, change your code for the ones that touch what
   you call, and fix what `@deprecated` warnings in your IDE or PHPStan point at. Test with a **copy** of the real data
   (a SQLite file is a copy of the file, for MySQL a restored dump) before the production server runs it.
4. **Back up first** if an entry names a data format ([What libdb writes](#what-libdb-writes-into-your-database)): a
   `mysqldump` of the schema, or for SQLite a backup made as described in [Operating on MySQL and SQLite](mysql.md#sqlite-what-survives-what).
5. **Check [Compatibility](compatibility.md)** for the PHP, server and database versions that the new release needs: raising
   one is a `Breaking:` entry too.

Your tables are created from **your** entity classes, so a new libdb version does not change them by itself: libdb does not
alter an existing table on its own (`createTable()` creates a missing one and only checks the columns; `addMissingColumns()`
and your migration steps change a table when *you* call them, see [Schema](schema.md)).
What can differ between libdb versions is how the same tables are read and written, which is why the formats in
[What libdb writes](#what-libdb-writes-into-your-database) are part of the contract.

### Servers with different libdb versions on one database

Rolling an upgrade over several servers that share one MySQL database (see [Several servers](multi-server.md)) means that for
a while two versions of libdb write the same tables.

- **Within a minor version (patch releases), this is safe.** The formats in
  [What libdb writes](#what-libdb-writes-into-your-database) do not change in a patch release: the type mapping, the index
  names, the collation of new tables, and the `libdb_migrations` table (`name`, `version`, `applied_at`) stay as they are, so
  a server on `0.1.4` reads and writes what one on `0.1.3` wrote, and the other way round.
- **Across minor versions, only if no `Breaking:` entry between them touches a persisted format.** If one does, stop
  every server, upgrade all of them, then start them. If none does, a rolling upgrade works, but the behaviour of the
  *code* still differs between the versions that run side by side (a fixed bug, a new default), so keep the time of mixed
  versions short.
- **`libdb_migrations` is compatible in both directions** as long as the contract above holds: a migration step is recorded
  by name and version, and any libdb version reads the rows of any other, so two servers that run `migrate()` with the same
  steps agree on what is applied. The race of two servers that start a *new* step at the same moment is described in
  [Several servers](multi-server.md#schema-changes-and-migrate); upgrading libdb does not add to it.
- **A change of your own entity classes is a different upgrade.** If the new plugin version adds a column, the old one
  still running on the other server sees a table that has a column it does not know, and its `createTable()` reports it
  as an extra column (`SchemaMismatchException`) at start-up. That is about your plugin, not libdb: stop every old server
  first, or add the column with a [migration](schema.md#migrations) before the new plugin starts.

### Rolling back

- **The code:** put the previous plugin phar back (or `composer require presentkim/libdb:<old version>` and rebuild). The
  data needs no step back within a minor version, because the formats did not change.
- **Across a minor version,** a rollback is safe only if the data that the newer libdb wrote can be read by the older one:
  read the `Breaking:` entries of that upgrade the other way round, and restore the backup of step 4 if one of them
  changed a format. Changes that **your** migration steps made (a new column, a dropped table) are not undone by
  downgrading the library.
- Whatever you do, stop the servers that you roll back first, and do not mix a restored backup with servers that still run:
  the rows that they wrote after the backup are lost with it.

## Releasing

### Release checklist

Whoever tags goes through this list, in order. Nothing is skipped because "it is only a patch".

1. **CI is green on every job** of the commit to be tagged that is not marked as optional: `PHP 8.4` and `PHP 8.5`, all
   `MySQL` jobs (8.0, 8.4, 9.7, and 8.4 on PHP 8.5), both `MariaDB` jobs (10.11 and 11.4), `MySQL over TLS`, and both
   `Real server (PocketMine)` jobs (the PHP 8.4 one also runs the two-process test of [Several servers](multi-server.md#what-the-tests-prove-and-what-they-do-not)).
   A red weekly "Latest inputs" job is not a gate, but do not tag over one without a reason written in the Changelog
   ([Compatibility](compatibility.md#the-floating-versions-job)). A test (`CompatibilityDocsTest`) fails when `ci.yml` has a
   job that gates a push (no `continue-on-error`, not only for the schedule) that this step does not name, so the list
   cannot fall behind the workflow.
2. **The Changelog is ready.** Everything under `Unreleased` (or `0.1.0 (unreleased)` for the first release) moves under a
   heading `## <version> (YYYY-MM-DD)` and a new empty `Unreleased` section is added above it. Every breaking change has a
   `Breaking:` entry, every deprecation a "Deprecated" entry, a data-loss fix starts with `Data loss:`.
3. **The reference is regenerated:** `composer docs` and commit the result. `composer docs:check` is a CI step and must
   pass.
4. **The pages that name a version are right.** [Compatibility](compatibility.md) (its table is checked against `run.sh`,
   `ci.yml` and `run.sh` by a test), the install lines of the README and of
   [Getting started](getting-started.md#step-0-require-libdb-before-and-after-the-first-release), and, for the **first**
   release, the sentences on this page and in the Changelog that say it is not tagged yet.
5. **Tag** the commit with the bare version, no `v` (`0.1.0`), as an annotated tag, and push it. The version is in the tag
   and the Changelog only: `composer.json` carries no `version` key.
6. **Packagist** takes the tag from the GitHub webhook. The package `presentkim/libdb` is already on Packagist (it is
   listed there as `dev-main`, which `repo.packagist.org` serves), so nothing has to be submitted for the first release.
   Open the package page and check that the new version is listed with the right commit; if the webhook is missing, use
   "Update" on that page once.
7. **Check the install** from a clean directory: `composer require presentkim/libdb:~<minor>` finds the version, and the
   test plugin of Getting started builds with it.

### Yank policy

A release that turns out to be broken is **never deleted**: a deleted tag breaks every `composer.lock` that already
points at it and makes the history impossible to check. Instead:

1. **A patch release follows** with the fix, as soon as there is one (`0.1.1` for a broken `0.1.0`). It is the version that
   a `~0.1.0` constraint picks up by itself.
2. **The Changelog marks the broken release as yanked**: its heading gets `[YANKED]` and one line says what was wrong, which
   versions are affected, and which version to use. For a bug that loses or corrupts data the fixing entry starts with
   `Data loss:` as described [above](#security-reports-and-data-loss-fixes).
3. **The GitHub release** of the broken tag is edited to say the same and marked as a pre-release, so it is not shown as the
   latest one. The tag stays.
4. **Packagist:** the version stays listed. If it must not be picked by an unconstrained `composer require`, the fix
   release is the answer (Composer takes the newest stable version); an advisory in the Changelog covers anyone who pinned
   the broken one.

A bad *tag* (the wrong commit, tagged by mistake and not yet seen by anyone) may be corrected within the first hour, with a
note in the Changelog. Once a tag was installed by anyone, it is left alone and the next patch release replaces it.

## Next

- Upgrading, and mixed versions on one database: [Upgrading libdb](#upgrading-libdb) (above)
- Every guarantee in one table: [Guarantees at a glance](guarantees.md)
- Making a release: [Release checklist](#release-checklist)
- Which PHP, server and database versions are tested: [Compatibility](compatibility.md)
- What changed: [Changelog](../CHANGELOG.md)
