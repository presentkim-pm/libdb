# Operating on MySQL and SQLite

**What you will learn:** the server settings and network setups that decide whether libdb runs quietly on MySQL: idle
timeouts, packet size, lock waits, failover and proxies, and what SQLite really guarantees after a crash or a power
loss. Every key of the libdb config is in [Configuration](configuration.md); this page is about the database server
around it.

## Idle connections and `wait_timeout`

libdb keeps `worker-limit` connections open for as long as the database is open, and does not send keep-alive
statements. MySQL closes a connection that has been idle longer than `wait_timeout` (28800 s, 8 hours, by default; many
shared hosts set it to 60 s or less). libdb does not connect as an interactive client, so `wait_timeout` is the value
that counts, not `interactive_timeout`.

What happens to the first statement after the server dropped the connection:

| Where the statement is | Result |
|------------------------|--------|
| outside a transaction, and the statement never reached the server (error 2006, or 4031 "disconnected for inactivity") | libdb reconnects **once**, runs `init-commands` again and re-runs the statement. You see nothing, only a slightly slower query |
| inside a transaction | the transaction is gone with its connection: every later statement and the `COMMIT` fail, so the whole `transaction()` fails with an `SqlException` (error 2006 for the statement that found the dead connection). Run the transaction again ([Retrying](transactions.md#retrying)) |
| the connection broke while the server was working (2013), a write or a `COMMIT` | **outcome unknown**, never re-run by libdb ([Errors](errors.md#outcome-unknown)) |

So an idle timeout costs you one failed statement at worst, never a silent duplicate. To avoid it anyway, raise the
timeout for libdb's own connections in the config; it is applied again after every reconnect:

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
as transient. libdb's `read-timeout` defaults to **30 s**, so with both defaults the client gives up first: the
statement ends as a lost connection with an **unknown outcome**, not as a clean 1205. Keep the lock wait below the read
timeout:

```yaml
database:
  mysql:
    read-timeout: 30
    init-commands:
      - "SET SESSION innodb_lock_wait_timeout = 10"
```

## `max_allowed_packet` and big batches

libdb groups work by **count**, not by size: an entity flush and `batchInsert()` send up to **500 rows and 30 000
parameters** in one statement (and update groups of up to 200 rows), whatever the rows weigh. A statement larger than the
server's `max_allowed_packet` is refused (error 1153) or the connection is dropped, and then the whole statement fails,
not just the big row. MySQL 8 defaults to 64 MiB, MariaDB to 16 MiB, and some hosts set 1 to 4 MiB.

- 500 rows of 1 KB are 0.5 MB, harmless. 500 rows with a large `TEXT`, `BLOB` or `#[Json]` value (100 KB each) are 50 MB:
  too much for a small limit.
- If an entity can hold large values, either raise `max_allowed_packet` on the **server** (the session value is
  read-only in MySQL 8, so `init-commands` cannot do it), or write those entities one at a time with
  `yield from $repo->save($e)`, or keep the large value out of the table (a file, or a separate table that you write in
  smaller steps).
- Error 1153 is permanent, so a flush that fails with it drops the entities of that statement and names them in the
  `EntityFlushException` ([Errors](errors.md#when-a-flush-fails)). Look for it in the log after a change that made rows bigger.

## Strict mode and key length

- libdb does not set `sql_mode`. MySQL 8 is strict by default: a value that is too long for its column is an error. A
  server with strict mode off cuts it silently, which can make two different names collide on a unique index. Leave
  the strict default on.
- `utf8mb4` takes up to 4 bytes per character, and an InnoDB index key may hold 3072 bytes. A `#[Varchar(n)]` column in an
  index therefore must be at most 768 characters, and the columns of a composite index share the 3072 bytes
  (`#[Varchar(36)]` plus `#[Varchar(32)]` is 272 bytes, no problem). A longer indexed column makes `createTable()` fail
  with the server's "specified key was too long" error.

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

## Connections and `max_connections`

The sum of `worker-limit` over every plugin and every server is the number of connections: keep it well below
`max_connections` (151 by default). Error 1040 "too many connections" is transient in libdb, but a plugin that cannot connect at
start fails at `createTable()` ([Configuration](configuration.md#sizing-worker-limit)).

## SQLite: what survives what

libdb opens a database file in WAL mode with `synchronous = NORMAL`. Once `save()` (or the flush at the end of the tick)
has returned:

| Event | Committed data |
|-------|----------------|
| the plugin throws, the server process is killed or crashes | **kept**: the commit is in the WAL file, which the operating system has |
| the operating system crashes or the power fails | the **last few commits can be lost**, that is the transactions after the last WAL sync. The database is **not corrupted**; it is a consistent older state |

`synchronous = NORMAL` is the price of fast commits (a sync of the WAL at each commit is `FULL`, which libdb does not
use). If a power loss must not lose a purchase, keep that data in MySQL, or accept the window. A `:memory:` database loses
everything when the server stops.

Files and backups:

- A WAL database is the file **plus** `data.sqlite-wal` and `data.sqlite-shm` next to it. Copying only the main file of
  a database that is in use gives you an old or inconsistent copy. Back up with the `sqlite3` tool's `.backup`, with
  `VACUUM INTO 'copy.sqlite'`, or stop the server first.
- Do not put the file on a network file system (NFS, SMB): WAL needs shared memory that they do not provide.
- Only one process should write the file. A second one waits up to 5 seconds for the lock and then fails with a transient
  error ([Errors](errors.md#error-codes-at-a-glance)).

## Next

- Every config key, sizing the pool: [Configuration](configuration.md)
- What each exception means, retries and shutdown: [Errors](errors.md)
- Several servers on one database: [Several servers](multi-server.md)
