# Compatibility

**What you will learn:** which versions of PHP, PocketMine-MP, SQLite and MySQL libdb is built for, which of them the
automated tests run on, and which SQL features each one needs.

"Tested" means that the CI workflow (`.github/workflows/ci.yml`) runs the test suite on it. "Expected to work" means
that libdb uses nothing that the version lacks, but nobody runs it there automatically.

| Component | Version | Status |
|-----------|---------|--------|
| PHP | 8.4, 8.5 | **Tested**: static analysis and the whole suite on SQLite, on both |
| PHP | 8.3 and older | Not supported (libdb uses PHP 8.4 features) |
| PocketMine-MP | 5 (`api: 5.0.0`), stock or [axolotl-pm](https://github.com/axolotl-pm/PocketMine-MP) | The suite compiles against axolotl-pm 5.51 and newer. The worker threads need a real server with `pmmpthread`: CI uses `createDirect()` (every query on the calling thread) and a fake executor, so the thread layer is covered by your own test on a real server |
| SQLite | **3.24 or newer** | **Tested** with the SQLite that the CI runner's PHP is linked against. 3.24 (2018) is the first with `ON CONFLICT ... DO UPDATE` (upserts); older ones fail on `upsert()` |
| MySQL | 8.4 | **Tested** (CI runs the `mysql` test group on `mysql:8.4`) |
| MySQL | 8.0 | Expected to work.  libdb uses `JSON` columns, `ON DUPLICATE KEY UPDATE`, `utf8mb4_bin` and `utf8mb4_unicode_ci`, which MySQL 8.0 has |
| MariaDB | 10.6 and newer | Expected to work, **not tested**. The driver talks the same protocol, but a few things differ: its `JSON` type is `LONGTEXT` (libdb stores JSON text, so the data is fine, but the server does not validate it), the default collation differs, and a few server-specific error numbers differ from the ones in [Errors](errors.md#error-codes-at-a-glance). Try it on a copy first |
| PHP extensions | `sqlite3` for SQLite, `mysqli` for MySQL | The server's own build has them and `pmmpthread`; `composer.json` lists them under `suggest`, not `require` |

## What each database needs

| Feature | SQLite | MySQL |
|---------|--------|-------|
| `upsert()` | `INSERT ... ON CONFLICT (...) DO UPDATE` (3.24) | `INSERT ... ON DUPLICATE KEY UPDATE`, with `VALUES(col)` for the new value |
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
- Every config key: [Configuration](configuration.md)
