# Compatibility

**What you will learn:** which versions of PHP, PocketMine-MP, SQLite and MySQL libdb is built for, which of them the
automated tests run on, and which SQL features each one needs.

"Tested" means that the CI workflow ([`ci.yml`](https://github.com/presentkim-pm/libdb/blob/main/.github/workflows/ci.yml)) runs the test suite on it. "Expected to work" means
that libdb uses nothing that the version lacks, but nobody runs it there automatically.

| Component | Version | Status |
|-----------|---------|--------|
| PHP | 8.4, 8.5 | **Tested**: static analysis and the whole suite on SQLite, on both. The real server job runs PHP 8.4 only (the 8.4 ZTS binary of pmmp/PHP-Binaries, 8.4.16 when this was written): there is no PocketMine PHP 8.5 binary in the job |
| PHP | 8.3 and older | Not supported (libdb uses PHP 8.4 features) |
| PocketMine-MP | axolotl-pm 5.51 and newer | **Tested**: compiled against and run with (`require-dev` has `axolotl-pm/pocketmine-mp ^5.51`), and a **real server** runs libdb in CI: the newest release of axolotl-pm/PocketMine-MP (5.51.3 when this was written), see [below](#what-the-real-server-job-runs) |
| PocketMine-MP | stock `pocketmine/pocketmine-mp` 5.x | **Not tested, and not the platform libdb is built on.** `composer.json` requires `pocketmine/pocketmine-mp ^5.0`, which says that libdb is *meant* for PocketMine-MP 5 (it uses `PluginBase`, `Server`, the scheduler, `Thread` and the snooze sleeper), but **no CI job runs against stock PocketMine**, and none against 5.0 to 5.50. If you run stock, test on your server |
| `pmmpthread`, worker threads | the one in the PHP binary of the server (6.3.0 when this was written) | **Tested** by the CI job "Real server (PocketMine)": `Database::create()` with its worker threads, SQLite on one worker, MySQL on three. The other jobs use `createDirect()` and a fake executor |
| SQLite | newest on the CI runner | **Tested** with the SQLite that the runner's PHP is linked against (a recent 3.x), not with a fixed version |
| SQLite | **3.24** up to that | Expected to work, **not tested**: 3.24 (2018) is the first with `ON CONFLICT ... DO UPDATE` (upserts); older ones fail on `upsert()`. `RENAME COLUMN` in your own migration needs 3.25 |
| MySQL | 8.4 | **Tested** (CI runs the `mysql` test group on `mysql:8.4`, and the benchmark, and the real server job uses it too) |
| MySQL | 8.0 | **Tested** (CI runs the `mysql` test group on `mysql:8.0`). MySQL 8.0 reached end of life in April 2026: it works, but plan the upgrade. libdb uses `JSON` columns, `ON DUPLICATE KEY UPDATE`, `utf8mb4_bin` and `utf8mb4_unicode_ci`, which 8.0 has |
| MySQL | 9.x | **Tested** on the newest 9.x tag that the CI matrix names (`mysql:9.7` today; the matrix in `ci.yml` is the list), not on the ones before it. `mysql_native_password` accounts do not exist in 9.x, see [Operating on MySQL](mysql.md#server-versions-80-84-9x-and-mariadb) |
| MariaDB | 10.6 and newer | Expected to work, **not tested** (the upsert needs `VALUES()`, which MariaDB keeps). The driver talks the same protocol, but a few things differ: its `JSON` type is `LONGTEXT` (libdb stores JSON text, so the data is fine, but the server does not validate it), the default collation differs, and a few server-specific error numbers differ from the ones in [Errors](errors.md#error-codes-at-a-glance). Try it on a copy first |
| 32-bit PHP, Windows hosts | | Not tested |
| PHP extensions | `sqlite3` for SQLite, `mysqli` for MySQL | The server's own build has them and `pmmpthread`; `composer.json` lists them under `suggest`, not `require` |

## What the real-server job runs

The CI job "Real server (PocketMine)" (`tests/server/run.sh`, plugin in `tests/server/plugin`) starts a real
**axolotl-pm/PocketMine-MP** server: the `PocketMine-MP.phar` of the newest GitHub release (5.51.3 when this page was
written), on the PHP binary that pmmp/PHP-Binaries publishes for PocketMine-MP 5 (`pm5-php-8.4-latest`: PHP 8.4.16 ZTS
with `pmmpthread` 6.3.0, `sqlite3`, `mysqli`). Stock `pmmp/PocketMine-MP` is **not** run there. The
plugin is built as a phar in two ways and started with each:

- **shaded**: php-scoper over `src/` and `vendor/` (the release build of [Getting started](getting-started.md#b-a-release-shaded-phar)),
- **quick**: `vendor/` packed as it is (the quick test build).

It also builds and starts `tests/docs/coinshomes`, the plugin of the getting-started page, with the exact commands of
that page. The plugin runs `Database::create()` on SQLite (one worker thread) and on MySQL 8.4 (three worker threads), an
entity with `createTable`, `add`, a property change that the end-of-tick flush sends (checked on a later tick), a DSL
table, a transaction (commit and rollback), raw queries, `async()->then()`, `named()` queries of a PSF file, 1000
changed entities, and measures the round trip of an awaited `SELECT` ([Performance](performance.md#on-a-real-server-threaded)).
Then it writes a JSON file, stops the server and the job fails unless every check passed.

Not covered by that job: a player on the server (no client connects, so event handlers and commands are not run), more
than one plugin using libdb at the same time, MariaDB, PHP 8.5 and stock PocketMine-MP.

## Which PocketMine-MP versions a libdb version follows

libdb `0.x` is built and tested against axolotl-pm/PocketMine-MP 5.51 and newer. A change in PocketMine-MP that libdb
cannot follow (a removed class, a different thread API) is handled like a new minimum: libdb raises its minimum in a
minor version with a `Breaking:` entry in the Changelog, never in a patch ([Stability](stability.md#platform-versions)).
Until then libdb is not promised to work on a newer PocketMine-MP than the one in CI.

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
| JSON | stored as `TEXT` | `JSON` column |
| Text collation | `BINARY`, or `NOCASE` | `utf8mb4_bin`, or `utf8mb4_unicode_ci`; connection charset `utf8mb4`; tables are `ENGINE=InnoDB` |
| Transactions | `BEGIN IMMEDIATE` | `BEGIN`, the isolation level of the server (`REPEATABLE READ` for InnoDB) |

libdb never generates `RETURNING` (generated ids come from the driver), window functions or common table expressions. Raw SQL
is passed to the database as it is, so what you write there needs what your server version supports.

## Next

- What counts as a stable promise: [Stability](stability.md)
- Server settings that matter on MySQL, and SQLite durability: [Operating on MySQL and SQLite](mysql.md)
- Every config key: [Configuration](configuration.md)
