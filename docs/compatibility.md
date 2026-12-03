# Compatibility

**What you will learn:** which versions of PHP, PocketMine-MP, SQLite and MySQL libdb is built for, which of them the
automated tests run on, and which SQL features each one needs.

> [!NOTE]
> **Source of truth.** Every version on this page is what the commit that last changed this page says. It has no dates, and
> it is not a promise about today: the versions that run are the ones in
> [`ci.yml`](https://github.com/presentkim-pm/libdb/blob/main/.github/workflows/ci.yml),
> [`tests/server/run.sh`](https://github.com/presentkim-pm/libdb/blob/main/tests/server/run.sh) and `composer.json`. A test
> (`CompatibilityDocsTest`) fails when the pins in the table of [exact versions](#exact-versions-that-ci-runs) differ from
> those files, so the table cannot drift unnoticed.

**The short answer for PocketMine-MP:** libdb is developed and tested on axolotl-pm 5.51 and newer, Composer allows any
PocketMine-MP 5 (`pocketmine/pocketmine-mp ^5.0`), and stock PocketMine-MP is not tested. The rows below say the same in
more detail, and every page of this documentation uses that wording.

"Tested" means that the CI workflow ([`ci.yml`](https://github.com/presentkim-pm/libdb/blob/main/.github/workflows/ci.yml)) runs
the test suite on **exactly that version**, on every push. Only the versions in the [list below](#exact-versions-that-ci-runs)
are tested; a range such as "5.51 and newer" is what libdb is built for, not what is run. "Expected to work" means that
libdb uses nothing that the version lacks, but nobody runs it there automatically. A weekly job runs the newest versions
as well, see [the floating versions](#the-floating-versions-job).

| Component | Version | Status |
|-----------|---------|--------|
| PHP | 8.4 | **Tested** everywhere: static analysis and the unit suite on SQLite, the `mysql` group on MySQL 8.0, 8.4 and 9.7, and the real server (the PHP 8.4 ZTS binary of the pinned `php-build-524`) |
| PHP | 8.5 | **Tested** in three jobs: static analysis and the unit suite on SQLite, the `mysql` group on MySQL 8.4, and the real server (the PHP 8.5 ZTS binary of the same pinned release of pmmp/PHP-Binaries, SQLite and MySQL 8.4). **Not tested**: PHP 8.5 on MySQL 8.0 and 9.7 |
| PHP | 8.3 and older | Not supported (libdb uses PHP 8.4 features) |
| PocketMine-MP | axolotl-pm/PocketMine-MP **5.51.3** | **Tested**: a real server of that release runs libdb in CI (SQLite and MySQL, shaded and quick phar, PHP 8.4 and 8.5) |
| PocketMine-MP | axolotl-pm/pocketmine-mp, newest `^5.51` | **Tested** for the unit tests only: static analysis and PHPUnit compile and run against the newest release that `require-dev` (`^5.51`) allows when the job runs. A library does not commit its `composer.lock`, so this is not pinned |
| PocketMine-MP | axolotl-pm 5.51.0 to 5.51.1, and the newer ones | Built for ("5.51 and newer" is the **documented** line, the one that development and the tests use; `composer.json` does **not** enforce it, see the next row), **not individually tested**. The newest release is run once a week by the [floating versions](#the-floating-versions-job) job, which does not block anything |
| PocketMine-MP | what `composer.json` enforces | **`pocketmine/pocketmine-mp ^5.0`** in `require`, so Composer accepts any 5.x. The 5.51 line is only in `require-dev` (`axolotl-pm/pocketmine-mp ^5.51`): development, static analysis and every CI job use axolotl-pm 5.51 or newer, and nothing older is run. The constraint is wider than what is tested on purpose, so that a server that already has a compatible PocketMine does not need a second one |
| PocketMine-MP | stock `pocketmine/pocketmine-mp` 5.x | **Allowed by the constraint, not tested.** `composer.json` requires `pocketmine/pocketmine-mp ^5.0`, and `axolotl-pm/pocketmine-mp` declares that it replaces it, so a project that requires axolotl-pm already satisfies that line with it (that is what CI compiles against, from `require-dev`), while a project that requires neither gets the **stock** package. libdb uses only `PluginBase`, `Server`, the scheduler, `Thread` and the snooze sleeper, which stock 5.x also has, so it may work, but **no CI job runs against stock PocketMine**, and none against axolotl 5.0 to 5.50. Stock builds may ship a PHP older than 8.4, which libdb refuses. Test on your server first |
| `pmmpthread`, worker threads | the one in the PHP binary of the pinned release (its CI log prints the version) | **Tested** by the CI job "Real server (PocketMine)": `Database::create()` with its worker threads, SQLite on one worker, MySQL on three. The other jobs use `createDirect()` and a fake executor |
| SQLite | the one the PHP of the job is linked against (the unit jobs and the PocketMine binary link different ones; the CI log prints each) | **Tested** with those two. Not with a fixed older version |
| SQLite | **3.24** up to that | Expected to work, **not tested**: 3.24 (2018) is the first with `ON CONFLICT ... DO UPDATE` (upserts); older ones fail on `upsert()`. `RENAME COLUMN` in your own migration needs 3.25. **Parameters per statement:** before SQLite 3.32 (2020; Ubuntu 20.04 ships 3.31) a statement takes at most 999 bound values, from 3.32 on 32 766. libdb reads `SQLite3::version()` when `Database::create()` or `createDirect()` opens a SQLite database and keeps its own statements below that limit (multi-row `INSERT`, grouped `UPDATE`, the lookup of several ids): on 3.24 to 3.31 a 500-row batch becomes several smaller statements. A build that was compiled with another `SQLITE_MAX_VARIABLE_NUMBER` is not detected: libdb assumes the default of its version. `UnitTest` coverage: `ParamLimitTest` simulates the old limit, no CI job runs a real 3.24 to 3.31 |
| MySQL | 8.4 | **Tested** (CI runs the `mysql` test group on `mysql:8.4` with PHP 8.4 and 8.5, and the benchmark, and the real server job uses it too) |
| MySQL | 8.0 | **Tested** (CI runs the `mysql` test group on `mysql:8.0`, PHP 8.4). MySQL 8.0 is past its upstream end of life: it works, but plan the upgrade. libdb uses `JSON` columns, `ON DUPLICATE KEY UPDATE`, `utf8mb4_bin` and `utf8mb4_unicode_ci`, which 8.0 has |
| MySQL | 9.x | **Tested** on the newest 9.x tag that the CI matrix names (the matrix in `ci.yml` is the list), not on the ones before it. `mysql_native_password` accounts do not exist in 9.x, see [Operating on MySQL](mysql.md#server-versions-80-84-9x-and-mariadb) |
| MariaDB | 10.11 and 11.4 | **Tested**: CI runs the `mysql` test group on `mariadb:10.11` and `mariadb:11.4` (job "MariaDB", PHP 8.4), with the same tests as for MySQL, including `MultiServerTest` and the `migrate()` lock. Not covered: the real-server job, TLS and the benchmark run on MySQL only. The author first ran the group by hand on MariaDB 10.11.14 |
| MariaDB | 10.6 to 10.10, 11.0 to 11.3, 11.5 and newer | Expected to work, **not tested** (the upsert needs `VALUES()`, which MariaDB keeps). The driver talks the same protocol, but a few things differ: its `JSON` type is `LONGTEXT` (libdb stores JSON text, so the data is fine, but the server does not validate it), the default collation differs, and a few server-specific error numbers differ from the ones in [Errors](errors.md#error-codes-at-a-glance). Try it on a copy first |
| 32-bit PHP, Windows hosts | | Not tested |
| PHP extensions | `sqlite3` for SQLite, `mysqli` for MySQL | The server's own build has them and `pmmpthread`; `composer.json` lists them under `suggest`, not `require` |

## Exact versions that CI runs

| Input | Version | Where it is pinned |
|-------|---------|--------------------|
| PocketMine PHP binary (real server job) | [pmmp/PHP-Binaries `php-build-524`](https://github.com/pmmp/PHP-Binaries/releases/tag/php-build-524): PHP 8.4 and PHP 8.5, ZTS, with `pmmpthread` (the job log prints the patch versions) | `PHP_TAG` in [`tests/server/run.sh`](https://github.com/presentkim-pm/libdb/blob/main/tests/server/run.sh) |
| Server (real server job) | axolotl-pm/PocketMine-MP **5.51.3** | `SERVER_VERSION` in `run.sh` |
| php-scoper (shaded build) | humbug/php-scoper **0.18.20** | `SCOPER_VERSION` in `run.sh` |
| PHP for the unit and MySQL jobs | the newest 8.4 and 8.5 that `shivammathur/setup-php` installs: **not pinned** | `ci.yml` |
| Unit tests: PocketMine-MP | the newest axolotl-pm/pocketmine-mp `^5.51` when the job runs: **not pinned** (no committed `composer.lock`) | `require-dev` in `composer.json` |
| Unit tests: tools | the newest PHPUnit and PHPStan that `require-dev` allows: **not pinned** | `require-dev` in `composer.json` |
| MySQL | the image tags `mysql:8.0`, `mysql:8.4`, `mysql:9.7` as of the commit that last changed this table (a tag moves with the patch releases of that line: **not pinned to a patch version**) | `ci.yml` |

What is pinned never changes by itself, so a green run says the same thing next week. The two rows "not pinned" (the PHP of
the unit jobs and the MySQL patch level) move on their own; each CI log prints the versions it ran. A new pin is a change
in `run.sh`, here and in `ci.yml` together.

## The floating versions job

A weekly job and a manual one (the "Latest inputs" jobs of `ci.yml`, `schedule` and `workflow_dispatch`) run the single-server checks of the real
server job (the `shaded` and `quick` builds; not `docs` or `multi`) with the **newest** release of the server, the PHP binary (`pm5-php-8.4-latest`) and php-scoper
(`LIBDB_INPUTS=latest tests/server/run.sh`), and the unit tests after a `composer update`. They have
`continue-on-error`: a red run never blocks a push or a release, it tells the maintainer that something changed upstream and
that the pins (and this page) need a look. A release should not be tagged while that job is red without a reason in the Changelog.

## What the real-server job runs

The CI job "Real server (PocketMine)" (`tests/server/run.sh`, plugin in `tests/server/plugin`) starts a real
**axolotl-pm/PocketMine-MP** server: the `PocketMine-MP.phar` of release 5.51.3, on the PHP binary of
`php-build-524` that pmmp/PHP-Binaries publishes for PocketMine-MP 5 (PHP 8.4 and, in the second matrix entry,
PHP 8.5, both ZTS with `pmmpthread`, `sqlite3`, `mysqli` and opcache with the JIT off). Stock `pmmp/PocketMine-MP`
is **not** run there. The plugin is built as a phar in two ways and started with each:

- **shaded**: php-scoper over `src/` and `vendor/` (the release build of [Getting started](getting-started.md#b-a-release-shaded-phar)),
- **quick**: `vendor/` packed as it is (the quick test build).

It also builds and starts `tests/docs/coinshomes`, the plugin of the getting-started page, with the exact commands of
that page. The plugin runs `Database::create()` on SQLite (one worker thread) and on MySQL 8.4 (three worker threads), an
entity with `createTable`, `add`, a property change that the tick flush sends (checked on a later tick), a DSL
table, a transaction (commit and rollback), raw queries, `async()->then()`, `named()` queries of a PSF file, 1000
changed entities, and measures the round trip of an awaited `SELECT`, idle and on a server with a 40 ms busy task in every
tick ([Performance](performance.md#on-a-real-server-threaded)). Then it writes a JSON file, stops the server and the job
fails unless every check passed.

The PHP 8.4 job has one more step, `tests/server/run.sh multi`: it starts **two** such servers at the same moment (own data
folders, ports 19132 and 19142) on the same MySQL 8.4 schema, and a second script checks both results and the final
rows. What the two processes do, and what that proves, is in
[Several servers](multi-server.md#what-the-tests-prove-and-what-they-do-not). It runs on PHP 8.4 only, not on 8.5.

Not covered by that job: a player on the server (no client connects, so event handlers and commands are not run), more
than one plugin using libdb at the same time, a Galera or Group Replication cluster (the two servers use one MySQL
server), MariaDB (the `mysql` group runs on it in its own job, not the real server), and stock PocketMine-MP.

## Which PocketMine-MP versions a libdb version follows

libdb `0.x` is built for axolotl-pm/PocketMine-MP 5.51 and newer (that is the documented and tested line; Composer itself only requires `pocketmine/pocketmine-mp ^5.0`, see the table above), and tested on 5.51.3 (real server) and the newest 5.51+ (unit tests). A change in PocketMine-MP that libdb
cannot follow (a removed class, a different thread API) is handled like a new minimum: libdb raises its minimum in a
minor version with a `Breaking:` entry in the Changelog, never in a patch ([Stability](stability.md#platform-versions)).
Until then libdb is not promised to work on a newer PocketMine-MP than the ones above.

"Minimum" on this page and in [Stability](stability.md#platform-versions) means this **tested floor**, 5.51. It is not what
Composer enforces (`^5.0`, so an older 5.x installs and is simply untested), and raising it, say to 5.60, is announced with a
`Breaking:` entry although `composer.json` stays as it is.

## Raising the minimums

A new minimum for PHP, PocketMine-MP, SQLite or MySQL is announced as a breaking change, see
[Stability](stability.md#platform-versions).

## What each database needs

| Feature | SQLite | MySQL |
|---------|--------|-------|
| `upsert()` | `INSERT ... ON CONFLICT (...) DO UPDATE` (3.24) | `INSERT ... ON DUPLICATE KEY UPDATE`, with `VALUES(col)` for the new value. `VALUES()` there is **deprecated since MySQL 8.0.20**: the server answers with a warning, not an error, and it still works on 8.4 and the 9.x of CI. See [Operating on MySQL](mysql.md#server-versions-80-84-9x-and-mariadb) |
| `orIgnore()` | `INSERT OR IGNORE` | `INSERT IGNORE` |
| Generated ids | `INTEGER PRIMARY KEY AUTOINCREMENT` | `AUTO_INCREMENT` |
| Entity `UPDATE` of several rows | one statement per row | one `UPDATE ... CASE` per set of changed columns |
| Parameters in one statement | 32 766 from 3.32, 999 before | 65 535 |
| JSON | stored as `TEXT` | `JSON` column |
| Text collation | `BINARY`, or `NOCASE` | `utf8mb4_bin`, or `utf8mb4_unicode_ci`; connection charset `utf8mb4`; tables are `ENGINE=InnoDB` |
| Transactions | `BEGIN IMMEDIATE` | `BEGIN`, the isolation level of the server (`REPEATABLE READ` for InnoDB) |

libdb never generates `RETURNING` (generated ids come from the driver), window functions or common table expressions. Raw SQL
is passed to the database as it is, so what you write there needs what your server version supports.

## Next

- What counts as a stable promise: [Stability](stability.md)
- Server settings that matter on MySQL, and SQLite durability: [Operating on MySQL and SQLite](mysql.md)
- Every config key: [Configuration](configuration.md)
