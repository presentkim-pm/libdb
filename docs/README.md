# libdb documentation

Start here when you land in `docs/` from a search or a link. Most pages open with a "What you will learn" line and end with a
"Next" list. The [project README](../README.md) has the pitch and the install steps.

## Which page first?

| You are | Read in this order |
|---------|--------------------|
| **New to libdb** and want a plugin that stores data | 1. [Getting started](getting-started.md) (one page: an eight-step fast path, then every file of a working plugin; the last part about publishing is optional), 2. [Entities](entities.md), 3. [Errors](errors.md), 4. [Configuration](configuration.md) |
| **Moving a plugin from libasynql** | 1. [Moving from libasynql](libasynql.md) (your config and `.sql` files work unchanged), 2. [Queries](queries.md), 3. [Entities](entities.md) when you want to drop the SQL files, 4. [Schema](schema.md) |
| **Running a server** (you deploy plugins that use libdb) | 1. [Operating on MySQL and SQLite](mysql.md), 2. [Configuration](configuration.md), 3. [Several servers](multi-server.md), 4. [Observability](observability.md), 5. [Upgrading libdb](stability.md#upgrading-libdb), 6. [Performance](performance.md) |
| **Evaluating libdb** before you adopt it | 1. [Stability](stability.md), 2. [Compatibility](compatibility.md), 3. [Performance](performance.md), 4. [Errors](errors.md), 5. [Guarantees at a glance](guarantees.md), then [Transactions](transactions.md) |
| **Looking up one method** | [API reference](reference.md) (start with `Database`, `EntityRepository`, `Entity`), and the [Glossary](glossary.md) for words |

## All pages

| Page | For | What is in it |
|------|-----|---------------|
| [Getting started](getting-started.md) | beginner | The first plugin (coins and homes) from nothing to a running server, an await-generator primer, errors, shutdown. Publishing (shading) is an optional last part |
| [Glossary](glossary.md) | beginner | Tick, flush, virion, phar, shading, identity map, ... in plain words |
| [Configuration](configuration.md) | everyone | Every config key with type and default, sizing the pool, PHP constructors |
| [Guarantees at a glance](guarantees.md) | operator, reviewer | Every guarantee in one table, with where it is documented and which test proves it |
| [Entities](entities.md) | plugin author | Attributes, types, lifecycle, when SQL is sent, guarantees, finders, one-to-many rows |
| [Queries](queries.md) | plugin author | Table classes, the typed DSL, raw SQL with list parameters, query files |
| [Transactions](transactions.md) | plugin author | Threads, ordering, isolation, read-modify-write, retries |
| [Errors](errors.md) | plugin author, operator | The exception hierarchy, which call throws what, where a bad config or connection shows up, error codes, failed flushes, shutdown time |
| [Schema](schema.md) | plugin author | Table creation and the start-up check, adding columns, migrations, collation |
| [Injection-safe queries](security.md) | plugin author | Bound values, identifiers, raw SQL, query files, `LIKE`, what is logged |
| [SQLite and MySQL differences](dialects.md) | plugin author | String length, integer width, JSON, collation, `LIKE`, upsert, generated ids |
| [Moving from libasynql](libasynql.md) | libasynql user | What carries over, a worked before/after plugin, call mapping, a checklist |
| [Several servers](multi-server.md) | plugin author, operator | Cache staleness, `#[Version]`, `#[Counter]`, `findOrCreate` races |
| [Operating on MySQL and SQLite](mysql.md) | operator | Idle timeouts, `max_allowed_packet`, lock waits, the grants the account needs, failover, MySQL backup and restore, SQLite backups |
| [Observability](observability.md) | operator | Statistics, slow queries, error hook, debug log |
| [Performance](performance.md) | operator, evaluator | Measured numbers, sizing the pool, batches, memory |
| [Stability](stability.md) | evaluator, operator | What is public API, the data formats libdb writes, deprecation, **[upgrading libdb](stability.md#upgrading-libdb)** |
| [Compatibility](compatibility.md) | evaluator, operator | Supported PHP, SQLite, MySQL and MariaDB versions, what CI tests |
| [API reference](reference.md) | everyone, to look things up | Every public class, method and attribute, generated from the docblocks |

Other files in the repository: the [Changelog](../CHANGELOG.md) (read its `Breaking:` entries before you upgrade) and
[SECURITY.md](../SECURITY.md) (how to report a vulnerability).
