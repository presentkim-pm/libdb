# Operating on MySQL and SQLite

**What you will learn:** the server settings and network setups that decide whether libdb runs quietly on MySQL: idle
timeouts, packet size, lock waits, the privileges of the account, failover and proxies, how to back up and restore a MySQL schema, and what SQLite really guarantees after a crash or a power
loss. Every key of the libdb config is in [Configuration](configuration.md); this page is about the database server
around it.

## Idle connections and `wait_timeout`

libdb keeps `worker-limit` connections open for as long as the database is open, and does not send keep-alive
statements (it only probes a connection that was idle, right before the next statement, see below). MySQL closes a connection that has been idle longer than `wait_timeout` (28800 s, 8 hours, by default; many
shared hosts set it to 60 s or less). libdb does not connect as an interactive client, so `wait_timeout` is the value
that counts, not `interactive_timeout`.

What happens to the first statement after the server dropped the connection. libdb only knows the error **number**, and
2006 ("server has gone away") does not prove that the statement was never sent: a proxy or a failover can drop a
connection after it took the statement (and mysqlnd even reports a read timeout as 2006, which libdb treats as 2013, see
below). So libdb never re-runs a write because of 2006 or 4031. Two rules keep this quiet in practice:

1. **The idle probe.** A connection that was **not used for more than 10 seconds** is probed with the statement `DO 1`
   before the next statement of yours. If the probe fails with a lost-connection error (2006, 2013, 4031), libdb
   reconnects silently, runs `init-commands` again and then sends your statement on the new connection. Nothing of yours
   was sent, so nothing can be applied twice. The probe costs one round trip, once per idle period, and is not sent inside
   a transaction.
2. **A `SELECT` is run again.** If a statement still finds the connection dead (the server dropped it within those 10
   seconds), libdb reconnects and runs it again **once, only if it is a `SELECT` outside a transaction**.

| Where the statement is | Result |
|------------------------|--------|
| idle for more than 10 s, outside a transaction | the probe finds the dead connection, libdb reconnects, your statement runs once on the new connection. You see nothing, only a slightly slower statement |
| dead connection found by a `SELECT` outside a transaction (error 2006 or 4031) | libdb reconnects **once**, runs `init-commands` again and re-runs the `SELECT`. You see nothing |
| dead connection found by any other statement outside a transaction: `INSERT`, `UPDATE`, `DELETE`, DDL, `BEGIN` (error 2006 or 4031) | **outcome unknown**: `SqlException` with `isOutcomeUnknown()`, not re-run. The connection is replaced for the next statement ([Errors](errors.md#outcome-unknown)) |
| inside a transaction | the transaction is gone with its connection: every later statement and the `COMMIT` fail, so the whole `transaction()` fails with an `SqlException` (error 2006 for the statement that found the dead connection). Run the transaction again ([Retrying](transactions.md#retrying)) |
| the connection broke while the server was working (2013), a write or a `COMMIT` | **outcome unknown**, never re-run by libdb ([Errors](errors.md#outcome-unknown)) |

So an idle timeout normally costs nothing (the probe), and costs one failed statement at worst, never a silent
duplicate: for a statement that is sent in the short window after the server dropped an unprobed connection, a write fails
with an unknown outcome and a `SELECT` is run again. There is no setting to switch the probe or the `SELECT` re-run off.
To avoid the failure anyway, raise the timeout for libdb's own connections in the config; it is applied again after every reconnect:

```yaml
database:
  mysql:
    init-commands:
      - "SET SESSION wait_timeout = 28800"
```

(A session value can be raised up to the limit that the server allows; a host that forbids it leaves the shorter
timeout, and the table above is what you get.) `mysql.read-timeout` is a different clock: it bounds one **running**
statement on the client side, not an idle connection.

## Lock waits against `read-timeout`

InnoDB waits `innodb_lock_wait_timeout` (50 s by default) for a row lock, then fails with error 1205, which libdb treats
as transient (running the transaction again can succeed). libdb's `read-timeout` defaults to **60 s**, longer than that, so
with both defaults the **server gives up first** and a lock wait ends as a clean, retryable 1205.

The footgun is a `read-timeout` **below** the lock wait (for example the 30 s of the development snapshots before 0.1.0): then the client gives up first, the
connection is dropped, and the statement ends as a lost connection (2013) with an **unknown outcome**, which the retry advice
of [Transactions](transactions.md#retrying) says not to re-run. The rule: `read-timeout` > `innodb_lock_wait_timeout`, always.
Change one, check the other. To fail faster on contention, shorten the lock wait and leave the read timeout alone:

```yaml
database:
  mysql:
    read-timeout: 60
    init-commands:
      - "SET SESSION innodb_lock_wait_timeout = 10"
```

The test `testTheDefaultReadTimeoutIsLongerThanTheDefaultLockWaitOfMysql` keeps the default above 50 s.

## TLS

`ssl: true` verifies the server certificate and its host name against the system CA bundle, `ssl.ca` against your own CA, and
`verify: false` encrypts without verifying (tests only). The rules, the exact CA lookup and what is tested are in
[Configuration: TLS to MySQL](configuration.md#tls-to-mysql). For a MySQL server that makes its own certificates, copy its
`ca.pem` to the machine of the plugin and set `ssl.ca`; the host you connect to must be a name in the server certificate
(the auto-generated certificate of MySQL has a made-up common name, so a connection by IP address is refused until you give
the server a certificate for its address).

## `max_allowed_packet` and big batches

libdb groups work by **count**, not by size, whatever the rows weigh. How many rows one statement holds depends on the
write:

- `batchInsert()`, and an entity flush of **new entities whose id you set yourself** (no unset `#[AutoIncrement]` property):
  up to **500 rows and 30 000 parameters** in one multi-row `INSERT`.
- A new entity **with a generated id** (an `#[AutoIncrement]` id that you left unset): on **MySQL it is one `INSERT` of its
  own**, so 1000 such `persist()` calls are 1000 statements (they still travel in one batch). MySQL may skip ids inside one
  multi-row `INSERT`, so libdb does not group them. On SQLite, entities with generated ids are grouped in up to 500 rows too.
  ([Performance](performance.md#results) has the cost.)
- Updates of entities that changed the same columns are grouped on MySQL in groups of up to **200 rows**.

A statement larger than the server's `max_allowed_packet` is refused (error 1153) or the connection is dropped. For a
multi-row statement that is the whole statement, not just the big row; for a MySQL entity with a generated id it is that
one entity's `INSERT`. MySQL 8 defaults to 64 MiB, MariaDB to 16 MiB, and some hosts set 1 to 4 MiB.

- 500 rows of 1 KB are 0.5 MB, harmless. 500 rows with a large `TEXT`, `BLOB` or `#[Json]` value (100 KB each) are 50 MB:
  too much for a small limit.
- If an entity can hold large values, either raise `max_allowed_packet` on the **server** (the session value is
  read-only in MySQL 8, so `init-commands` cannot do it), or write those entities one at a time with
  `yield from $repo->save($e)`, or keep the large value out of the table (a file, or a separate table that you write in
  smaller steps).
- Error 1153 is permanent, so a flush that fails with it drops the entities of that statement and names them in the
  `EntityFlushException` ([Errors](errors.md#when-a-flush-fails)). Look for it in the log after a change that made rows bigger.

## Server versions: 8.0, 8.4, 9.x and MariaDB

CI runs the MySQL tests on `mysql:8.0`, `mysql:8.4` and `mysql:9.7`, and on `mariadb:10.11` and `mariadb:11.4`
([Compatibility](compatibility.md)). MySQL 8.0 is past
its upstream end of life: it still works with libdb, but upgrade the server. Things that differ between the servers:

- **`VALUES()` in `upsert()`.** The one statement that uses it is the DSL `upsert()`: on MySQL libdb writes
  `INSERT ... ON DUPLICATE KEY UPDATE col = VALUES(col)`. MySQL **deprecated** `VALUES()` in that position in 8.0.20, in
  favour of a row alias (`INSERT ... AS new ... col = new.col`). On 8.0.20 and newer the server answers with a warning
  ("'VALUES function' is deprecated"), not an error: libdb does not turn warnings into exceptions, so the statement runs
  and the data is right. It is still accepted by 8.4 and by the 9.x server of the CI job. MariaDB does **not** have the
  row alias and relies on `VALUES()`, so libdb keeps it; entity writes (`persist()`, `save()`) do not use it. If a future
  MySQL removes `VALUES()`, libdb will switch to the alias form on MySQL (MariaDB keeps `VALUES()`) and the Changelog
  will say so.
- **9.x.** MySQL 9 is an "innovation" series that gets a new minor every few months; libdb is tested on the newest 9.x
  that exists at the time (the matrix of `ci.yml` is updated when a new one appears) and not on the ones in between.
  `caching_sha2_password` is the default login plugin since 8.4, and `mysql_native_password` was removed in 9.0: `mysqli`
  supports the default, but an account that still uses the old plugin must be recreated before it can log in to 9.x.
- **MariaDB** 10.11 and 11.4 run the same tests as MySQL in CI (job "MariaDB"); other versions are expected to work but
  are not tested, see [Compatibility](compatibility.md). `GET_LOCK` of the `migrate()` lock exists in MariaDB too. Its
  `JSON` is `LONGTEXT`, and the server-specific error numbers can differ.

## Strict mode and key length

- libdb does not set `sql_mode`. MySQL 8 is strict by default: a value that is too long for its column is an error. A
  server with strict mode off cuts it silently, which can make two different names collide on a unique index. Leave
  the strict default on.
- `utf8mb4` takes up to 4 bytes per character, and an InnoDB index key may hold 3072 bytes. A `#[Varchar(n)]` column in an
  index therefore must be at most 768 characters, and the columns of a composite index share the 3072 bytes
  (`#[Varchar(36)]` plus `#[Varchar(32)]` is 272 bytes, no problem). A longer indexed column makes `createTable()` fail
  with the server's "specified key was too long" error.
- **Index names are at most 64 characters on MySQL.** libdb names indexes `idx_<table>_<columns>` and
  `uq_<table>_<columns>`. A long table name plus several column names can exceed MySQL's 64-character limit for an
  identifier. libdb then keeps the first 55 characters of the name and appends `_` and the first 8 hex digits of the
  SHA-1 of the whole name (always exactly 64 characters), so two long names that start alike stay different. A name of
  64 characters or fewer is used as it is. The same name is used on SQLite. If you create such an index yourself in a
  migration, use the same name ([Schema](schema.md#migrations)) or let `createTable()` create it.

## A least-privilege account

libdb does not create the database: the `schema` of the config must exist, and the account needs rights **on that schema
only**. What the code sends, and what each statement needs:

| What libdb runs | Privilege |
|-----------------|-----------|
| every query of the DSL, raw SQL and entities: `SELECT`, `INSERT` (also `INSERT IGNORE` and `ON DUPLICATE KEY UPDATE`), `UPDATE`, `DELETE`, and `BEGIN`, `COMMIT`, `ROLLBACK` | `SELECT`, `INSERT`, `UPDATE`, `DELETE` |
| `SELECT ... FOR UPDATE` (`forUpdate()`) | `SELECT` plus `UPDATE` (or `DELETE`, or `LOCK TABLES`), which the line above already has |
| `createTable()`, `createMissing()`: `CREATE TABLE IF NOT EXISTS`, with the indexes and foreign keys inside the statement | `CREATE`; and `REFERENCES` on the referenced table when a table has a foreign key |
| `addMissingColumns()`: `ALTER TABLE ... ADD COLUMN` | `ALTER` |
| `migrate()`: `CREATE TABLE IF NOT EXISTS libdb_migrations`, then the steps that you wrote | `CREATE`, and whatever your steps do (a step with `CREATE INDEX` or `DROP INDEX` needs `INDEX`, `DROP TABLE` needs `DROP`) |
| the schema check of `createTable()` and `createMissing()`: `SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?` | nothing extra: every account may read `information_schema`. It only lists the tables on which the account has some privilege, so an account with the grants of the first row sees its own tables |
| the idle probe `DO 1` | none |
| `init-commands` | whatever you write. `SET SESSION ...` and `SET time_zone = '+00:00'` need none. A named zone (`'Europe/Berlin'`) needs the time zone tables of the server loaded and readable. `SET GLOBAL` needs an administrative privilege: do not put it in `init-commands`, set it on the server |

libdb itself never runs `DROP`, `TRUNCATE`, `CREATE DATABASE`, `GRANT` or `SHOW`, and it does not need `INDEX`: it creates
indexes inside `CREATE TABLE`. Give `INDEX` (and `DROP`) only if your own migration steps use them.

Two accounts, one for setup and one for running, is the strictest layout, but libdb opens a **single** account per
config and `createTable()` sends `CREATE TABLE IF NOT EXISTS` at every start. So an account that only has the first row
works only if the code that starts the plugin never calls `createTable()`, `createMissing()`, `addMissingColumns()` or
`migrate()`; otherwise keep `CREATE` and `ALTER` granted.

```sql
CREATE USER 'libdb'@'10.0.0.%' IDENTIFIED BY 'a long random password';

-- running only: the tables already exist
GRANT SELECT, INSERT, UPDATE, DELETE ON `minecraft`.* TO 'libdb'@'10.0.0.%';

-- plugin that creates and changes its tables (createTable, createMissing, addMissingColumns, migrate)
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, REFERENCES ON `minecraft`.* TO 'libdb'@'10.0.0.%';
-- and, only if your migration steps run CREATE INDEX or DROP INDEX:
GRANT INDEX ON `minecraft`.* TO 'libdb'@'10.0.0.%';
```

Grant on `schema.*`, not `*.*`, and restrict the host part of the account to the machines that run the server. The
account is the one in `mysql.username`; the password never appears in an exception message or in `var_dump()`.

## Failover, proxies and replicas

libdb opens its connections to the one host and port you configure and sends **every** statement there, reads included.

- **Point it at the primary.** A read replica or a read/write-splitting proxy rule breaks the guarantees: `findOrCreate()`
  and the identity map assume that a read sees your own earlier write, and a replica can lag.
- **Failover** (the primary changes, or restarts): the open connections die. The statement that finds a dead connection
  follows the table above: an idle connection is replaced transparently (once), a transaction is lost and fails as a
  whole, a write that was in flight has an unknown outcome. Make writes idempotent or check afterwards, as shown in
  [What to do after an outcome-unknown write](errors.md#what-to-do-after-an-outcome-unknown-write). The new connection is
  made to the same host name, so it reaches the new primary if the name (a DNS record, a virtual IP, a proxy) moved.
  While no server answers, work is kept and retried: entity changes stay queued and are retried with a growing delay
  ([When a flush fails](errors.md#when-a-flush-fails)), other queries fail with a transient error.
- **Proxies** (ProxySQL, HAProxy, MySQL Router): they sit between libdb and the server and are **not part of the tests**.
  What libdb needs from them is plain: one backend per client connection for the length of a transaction, session
  settings that survive (`init-commands` run on every new client connection, so a proxy that hands the next statement to a
  backend that did not get them breaks them; set them on the server then), and idle and response timeouts longer than
  yours. A proxy that closes an idle connection (HAProxy `timeout client`/`timeout server`, ProxySQL's `mysql-wait_timeout`)
  looks to libdb exactly like `wait_timeout`, and a proxy that cuts a long statement looks like a lost connection (2013,
  unknown outcome). Keep those timeouts above `read-timeout`.
- **Failover and the identity map.** After a failover that lost writes, the entities in memory can differ from what the new
  primary holds. `refresh()` an entity you care about, see [Several servers](multi-server.md).

## Galera and Group Replication

libdb assumes **one** MySQL server that all its statements reach, and says so for replicas above. A multi-primary cluster
(Galera, Percona XtraDB Cluster, MariaDB Galera, MySQL Group Replication in multi-primary mode) changes one thing that
libdb relies on, and it is not tested (the CI jobs use one server):

- **`GET_LOCK` is local to the node.** `migrate()` takes a named lock (`GET_LOCK`, [Schema: Two servers at
  once](schema.md#two-servers-at-once)) so that two plugin servers do not both apply a step. A user-level lock is a feature of
  the **one MySQL server** that holds the connection: Galera does not replicate it to the other nodes, and Group
  Replication does not replicate it to the other members. Two plugin servers that connect to **different nodes** can both get
  "the" lock and both run the same step. The lock only protects servers that connect to the **same node**.
- **What to do:** point **every** plugin server at **one writer node** (a single-primary group, or a proxy or virtual
  address that sends all libdb connections to one node and moves them on failover), or run `migrate()` from **one** plugin
  server (start that one first and the others after it has finished, or pass `lockTimeout: null` on the others).
  Steps that can run twice ([Schema](schema.md#mysql-ddl-commits-at-once-so-a-step-can-half-apply)) make a mistake harmless.
- Everything else (the identity map, `#[Version]`, `#[Counter]`) is described for one server in
  [Several servers](multi-server.md). How a cluster treats two conflicting writes on different nodes is the cluster's rule
  (Galera answers the loser with a deadlock error, 1213, which libdb treats as transient), and none of it is tested here.

## Connections and `max_connections`

The sum of `worker-limit` over every plugin and every server is the number of connections: keep it well below
`max_connections` (151 by default). Error 1040 "too many connections" is transient in libdb, but a plugin that cannot connect at
start fails at `createTable()` ([Configuration](configuration.md#sizing-worker-limit)).

## Backup and restore (MySQL)

libdb keeps its data in ordinary InnoDB tables of your schema, plus `libdb_migrations` if you use `migrate()` (no other
object: no triggers, procedures or events), so a normal logical dump is a complete backup. (A SQLite file is a different
story: [SQLite: what survives what](#sqlite-what-survives-what) says how to copy it, and `.backup` and `VACUUM INTO` are
the safe ways.)

**Dump.**

```sh
mysqldump --single-transaction --quick --no-tablespaces -u backup -p minecraft > minecraft-$(date +%F).sql
```

(`mariadb-dump` takes the same options.) `--single-transaction` reads every table from one consistent snapshot without
locking them, which is correct for **InnoDB**, the engine that libdb creates. The account needs `SELECT` on the schema
(`--no-tablespaces` avoids the `PROCESS` privilege). Things to know:

- **Do not run DDL during the dump.** `CREATE`, `ALTER` and `DROP` break the snapshot of `--single-transaction`.
  `createTable()`, `addMissingColumns()`, `createMissing()` and `migrate()` run DDL, so take the dump when no server starts
  or updates a plugin. A table that you created by hand with another engine (MyISAM) is not covered.
- **What the dump does not contain: the changes that are still in memory.** Entity changes wait for the tick flush (a task
  at the start of the next tick, retried with a back-off when MySQL is down) and are not in MySQL before it has been sent.
  A dump is a snapshot of what MySQL has committed, which is what a crash at that moment would have left. For a backup that
  includes everything the server knows:
  - **stop the server** (`close()` flushes first), then dump; or
  - from a command or a task, `yield from $db->flush()` (it sends the changes and waits for the answer without blocking the
    server) and start the dump after it. `$db->waitAll()` does the same and blocks the server thread, so use it only at
    shutdown. Changes made after the flush are not in the dump.
- A dump from a **replica** is fine and keeps the load off the primary. libdb itself must never read from a replica ([above](#failover-proxies-and-replicas)).

**Restore.**

1. **Stop every server that uses the schema.** A restore under running servers leaves their identity maps with entities
   that no longer match the rows ([Upgrading libdb](stability.md#upgrading-libdb) says the same for a rollback).
2. Restore into an empty schema: `mysql minecraft < minecraft-2026-01-01.sql`. The dump holds `libdb_migrations` with the
   other tables, which is what you want: it records which `migrate()` steps the restored tables already include.
3. Start one server first. `migrate()` applies the steps that the dump did not have yet (a dump from before an update gets
   the new steps now), and `createTable()` checks the layout.
4. **Never restore the plugin tables without `libdb_migrations`** (or the other way round). With the tables but no records,
   `migrate()` runs every step again from 1, and a step that is not written to run twice fails
   ([Schema](schema.md#mysql-ddl-commits-at-once-so-a-step-can-half-apply)). With the records but no tables, it believes the
   work is done and your queries fail with "table does not exist". If you restore a single table, check its rows in
   `libdb_migrations` against what the table has.

**Point in time.** A dump gives you the state at one moment. For "everything until 14:03" turn on the binary log
(`log_bin`) and keep it: restore the last dump, then replay the log with `mysqlbinlog` up to the time or position before
the mistake. Managed services (RDS, Cloud SQL, ...) offer this as point-in-time recovery of the whole instance, and
physical backup tools (Percona XtraBackup, `mariabackup`, MySQL Enterprise Backup) copy the data directory for large
databases. libdb does nothing special for any of them, and none of them is part of its tests.

## SQLite: what survives what

libdb opens a database file in WAL mode with `synchronous = NORMAL`. Once `save()` (or the tick flush)
has returned:

| Event | Committed data |
|-------|----------------|
| the plugin throws, the server process is killed or crashes | **kept**: the commit is in the WAL file, which the operating system has |
| the operating system crashes or the power fails | the **last few commits can be lost**, that is the transactions after the last WAL sync. The database is **not corrupted**; it is a consistent older state |

`synchronous = NORMAL` is the price of fast commits (a sync of the WAL at each commit is `FULL`, which libdb does not
use). If a power loss must not lose a purchase, keep that data in MySQL, or accept the window. A `:memory:` database loses
everything when the server stops.

Files and backups:

- A WAL database is the file **plus** `data.sqlite-wal` and `data.sqlite-shm` next to it. **Never copy a live WAL database
  with `cp` alone**: the main file is missing what is still in the `-wal` file (a copy of only the main file of a small new
  database can even lack its tables), so you get an old or inconsistent copy. How to back it up:
  - **While the server runs:** use SQLite's own online backup, which reads a consistent snapshot while libdb keeps writing.
    Both commands are run with the `sqlite3` command-line tool, outside the server:

    ```sh
    sqlite3 plugin_data/MyPlugin/data.sqlite ".backup 'copy.sqlite'"
    sqlite3 plugin_data/MyPlugin/data.sqlite "VACUUM INTO 'copy2.sqlite'"
    ```

    `VACUUM INTO` needs **SQLite 3.27** or newer (the tool's, not libdb's: libdb itself runs on 3.24) and fails if the
    target file exists already; it also writes a compacted copy. `.backup` has no such limits. Either way the copy is one
    plain file that needs no `-wal` or `-shm`.
  - **Flush first** if the copy must hold what the plugin knows: entity changes wait for the tick flush and are not in the
    file before it. From a command or a task, `yield from $db->flush()` (the same as for MySQL, see
    [Backup and restore](#backup-and-restore-mysql)), then start the backup command; changes after the flush are not in it.
  - **With the server stopped:** copy `data.sqlite` **together with** `data.sqlite-wal` and `data.sqlite-shm` if they exist
    (all three or none), to one folder; do not copy the main file alone. A clean shutdown normally
    checkpoints the WAL into the main file, but do not depend on it.
  - **Test the restore.** Open the copy (`sqlite3 copy.sqlite "PRAGMA integrity_check"` answers `ok`; a count of the rows of
    your main table shows that it is not empty) before you rely on it, and on a restore stop the server, replace the
    file and **delete** its old `-wal` and `-shm` files: SQLite could apply a `-wal` of the old database to the restored one.
- Do not put the file on a network file system (NFS, SMB): WAL needs shared memory that they do not provide.
- A MySQL schema has its own recipe: [Backup and restore (MySQL)](#backup-and-restore-mysql).
- Only one process should write the file. A second one waits up to 5 seconds for the lock and then fails with a transient
  error ([Errors](errors.md#error-codes-at-a-glance)).

## Next

- Every config key, sizing the pool: [Configuration](configuration.md)
- What each exception means, retries and shutdown: [Errors](errors.md)
- Several servers on one database: [Several servers](multi-server.md)
