# Configuration

**What you will learn:** every key of the `database:` config section, its type and default, how to size the connection
pool, and how to build the same settings in PHP instead of YAML.

## The section

`Database::create($plugin, $section)` takes the **`database:` section** of your plugin config, as
`$this->getConfig()->get("database")`. Not the whole config. The format follows libasynql, so an existing libasynql
section keeps working ([migration guide](libasynql.md)).

```yaml
database:
  type: sqlite            # "sqlite" or "mysql"

  sqlite:
    file: data.sqlite     # relative to the plugin data folder

  mysql:
    host: 127.0.0.1
    port: 3306
    username: root
    password: ""          # quote a numeric password: "1234"
    schema: myplugin
    connect-timeout: 5    # seconds
    read-timeout: 60      # seconds, 0 = forever. Keep it above innodb_lock_wait_timeout (50 s)
    # socket: /run/mysqld/mysqld.sock
    # ssl: true              # TLS, verified against the CA bundle of the system
    # ssl:                   # or: TLS, verified against your own CA
    #   ca: /etc/ssl/ca.pem
    #   cert: /etc/ssl/client.pem
    #   key: /etc/ssl/client-key.pem
    #   verify: true         # NEVER false outside a test, see "TLS to MySQL" below
    # init-commands:
    #   - "SET time_zone = '+00:00'"
    #   - "SET SESSION innodb_lock_wait_timeout = 10"

  worker-limit: 2         # MySQL only
  queue-limit: 10000      # both
  debug-log: false        # both
```

Only the section of the chosen `type` is read. The other one may stay in the file. A wrong type, a missing required key
or a missing `database:` section throws an `InvalidArgumentException` that names the key (for example
`mysql.schema is required`). A key that libdb does not know (a typo such as
`worker-limt`) is ignored, but `Database::create()` writes a warning with the key path to the plugin logger, so the
typo shows up at startup. Only the chosen `type` section is checked. `DatabaseConfig::fromArray()` alone does not warn; call `DatabaseConfig::unknownKeys()` if you build the config yourself.

## Every key

Keys are written as they appear in the YAML. "Dialect" says where the key has an effect.

| Key | Type | Default | Dialect | Meaning |
|-----|------|---------|---------|---------|
| `type` | string | required | both | `sqlite` or `mysql`, in any case. libasynql spellings `sqlite3`, `sq3` and `mysqli` also work |
| `sqlite.file` | string | `data.sqlite` | SQLite | Path of the database file, or `:memory:` for a database that lives as long as the server. A relative path is resolved against the plugin data folder and must stay inside it (no `..` escape). Use an absolute path to put the file elsewhere |
| `mysql.host` | string | `127.0.0.1` | MySQL | Server host name or address |
| `mysql.port` | int | `3306` | MySQL | 1 to 65535 |
| `mysql.username` | string | `root` | MySQL | |
| `mysql.password` | string | `""` | MySQL | A bare number in YAML is rejected so that it cannot change silently: write `password: "1234"`. Hidden from `var_dump()` and from exception messages |
| `mysql.schema` | string | required | MySQL | The database name. libdb does not create it |
| `mysql.connect-timeout` | int | `5` | MySQL | Seconds to wait for the server to accept a connection. At least 1 |
| `mysql.read-timeout` | int | `60` | MySQL | Seconds to wait for the answer to one statement. 0 waits forever. A statement that takes longer fails as a lost connection, with an **unknown outcome** ([Errors](errors.md#outcome-unknown)). Raise it for slow maintenance queries and `migrate()` steps. **Keep it above the `innodb_lock_wait_timeout` of the server** (default 50 s), see [the box below](#mysql-timeouts) |
| `mysql.socket` | string | `""` | MySQL | Path of a unix socket to use instead of host and port |
| `mysql.ssl` | `true`, `false` or map | `false` | MySQL | `true` encrypts and **verifies** the server certificate against the CA bundle of the system and checks that it matches `host` ([TLS to MySQL](#tls-to-mysql)). A map takes `ca` (the CA file that signed the server certificate, default `""` = the system bundle), `cert`, `key` (client certificate and key, default `""`) and `verify` (default `true`). **`verify: false` encrypts but accepts any certificate, so it protects against nobody who can reach the connection: tests only.** Any other value is rejected, never ignored |
| `mysql.init-commands` | list of strings | `[]` | MySQL | SQL run on every new connection, also after a reconnect. Each entry must not be empty |
| `worker-limit` | int | `2` | MySQL | Number of connections, each served by its own worker thread. 1 to 16. SQLite always uses one and ignores this key |
| `queue-limit` | int | `10000` | both | The most queries that may wait for a connection or an answer at once. At least 1. It is a **top-level** key of the section, not part of `mysql:` |
| `debug-log` | bool | `false` | both | Logs every query with its time through the plugin logger. It is a top-level key |

The type of each value is checked. A string where a number belongs, or the reverse, throws `InvalidArgumentException`.

## Threads

libdb starts **one thread per connection and no others**: `worker-limit` threads for a MySQL database, exactly **one** for
SQLite. The "watchdog" that notices a crashed worker is not a thread: it is a repeating task on the server thread
(every 10 ticks) that only looks at the workers. Every `Database::create()` has its own pool, so a server with
N plugins that each open a MySQL database with the default (2) runs `2 * N` libdb worker threads and `2 * N` connections to the
database; a plugin that opens two databases counts twice. Each worker keeps one MySQL connection (the memory of a worker
was not measured; it is the thread of `pmmpthread` plus one connection and its prepared statements). `createDirect()`
(tests) starts no thread.

## Sizing `worker-limit`

Each worker holds one MySQL connection and runs one statement at a time.

- **Start with the default (2).** One connection serves most plugins: libdb sends all the entity changes of a tick as
  one batch, so a busy server does not need many connections.
- A `transaction()` keeps its connection until it ends. With a pool of 2, two long transactions leave nothing for
  anyone else. Raise the limit if you run transactions in parallel.
- Every connection counts against the MySQL `max_connections` (151 by default). The total is
  `worker-limit` of every plugin and every server that uses that MySQL server. Stay well below the limit.
- More connections do not make one query faster. They only help when independent queries run at the same time. Two
  queries that you start without waiting for the first may run on different connections and finish in either order
  ([ordering](transactions.md#ordering)).
- SQLite has one connection (WAL mode), so reads queue behind writes. A read-only pool is not implemented.

## `queue-limit`

When more queries than this wait for a connection or an answer, the next query fails with a transient `SqlException`
instead of letting the queue grow without bound. The queries of a transaction (`BEGIN`, the body, `COMMIT`,
`ROLLBACK`) are never refused, so a full queue cannot leave a transaction open. Most plugins never reach the limit. If
you do, the cause is usually a loop that starts thousands of queries without waiting, and `batchInsert` or an entity
batch is the better tool.

## MySQL timeouts

The two timeouts keep a stuck server from blocking a worker, and with it `close()` in `onDisable`, for minutes.
`close()` has no timeout of its own: it waits until every running statement has finished or hit one of them. A
SQLite statement that waits for a lock gives up after 5 seconds with a transient error.

> [!WARNING]
> **`read-timeout` must stay above `innodb_lock_wait_timeout`.** MySQL waits 50 s (default) for a row lock and then
> answers error 1205, which libdb reports as **transient** (running the transaction again can succeed). libdb's
> `read-timeout` defaults to **60 s**, so a normal lock wait ends that way. If you lower `read-timeout` below the
> lock wait (for example the 30 s of the development snapshots before 0.1.0), the client gives up first: the connection is dropped, the
> statement fails as error 2013 with `isOutcomeUnknown()`, and the "transient, so retry" advice of
> [Transactions](transactions.md#retrying) no longer applies to it: an outcome-unknown write must not be repeated
> blindly. If you shorten the lock wait with `init-commands: SET SESSION innodb_lock_wait_timeout = 10`, leave `read-timeout`
> as it is. If you raise the lock wait above 60 s, raise `read-timeout` with it.

There is **no timeout for a whole transaction**: only each statement (`read-timeout`) and each lock wait are bounded, see
[How long can a transaction last?](transactions.md#how-long-can-a-transaction-last).

The server has timeouts of its own that interact with these: `wait_timeout` (idle connections), `innodb_lock_wait_timeout`
(50 s, shorter than the default `read-timeout` of 60 s) and `max_allowed_packet` (against big statements: multi-row inserts of up to 500 rows, see [the packet size](mysql.md#max_allowed_packet-and-big-batches)). They, and
failover and proxies, are in [Operating on MySQL and SQLite](mysql.md).

## TLS to MySQL

`ssl: true` (or a map without `verify: false`) makes libdb refuse the connection unless **the server certificate is signed
by a trusted authority and is valid for the `host` you connect to** (the host name or IP must be in the certificate's
subject alternative names, or its common name). What counts as trusted:

- With `ssl.ca: /path/ca.pem`: only the authority in that file. Use it for a server with a private CA or a self-signed
  certificate (copy the CA certificate of the server, `ca.pem` in the data directory of a MySQL that made its own certificates).
- Without `ca`: the CA bundle of the system. libdb looks at the `openssl.cafile` and `openssl.capath` of `php.ini`, then at the
  default locations of the OpenSSL that PHP uses (`openssl_get_cert_locations()`, `/etc/ssl/certs` on Debian), and hands
  what exists to the driver together with `MYSQLI_OPT_SSL_VERIFY_SERVER_CERT`. A server whose certificate was made by its own
  CA (the MySQL auto-generated one, for example) is **refused** this way, with an `SqlException` that says
  `certificate verify failed`: that is the verification doing its job. Give `ca`.

> [!CAUTION]
> **`verify: false` is not safe.** The traffic is still encrypted, but libdb accepts **any** certificate, so anyone who can
> sit between the server and MySQL can present their own, read the password and every row and change them. Use it for a
> test on a machine you control, never for a database across a network you do not own. If you wrote `verify: false` only
> to get a connection to a server with its own certificates, give `ca` instead.

What is tested: the config parsing and the choice of CA files by unit tests, and the connection itself in the
`MySQL over TLS` job of the [CI workflow](https://github.com/presentkim-pm/libdb/blob/main/.github/workflows/ci.yml): a server
with a certificate from a private CA is reached with the right `ca`, refused without `ca` (the system bundle does not know that
CA) and with an unrelated `ca`, and reached with `verify: false`. Not tested: a certificate that a public CA signed, client
certificates (`cert` and `key`) against a server that demands them, and `ssl` together with `socket` (a unix socket does not
leave the machine; do not combine them).

## PHP constructors

The same settings in code, for tests, or when the config does not come from a YAML section. Both factories throw
`InvalidArgumentException` for a value out of range. They return a `DatabaseConfig`, which `Database::create()` accepts
instead of the array.

```php
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\MysqlSsl;

$config = DatabaseConfig::sqlite("data.sqlite", queueLimit: 10000, debugLog: false);

$config = DatabaseConfig::mysql(
    host: "127.0.0.1",
    username: "root",
    password: "",
    schema: "myplugin",
    port: 3306,
    workers: 2,                    // the YAML key is worker-limit
    queueLimit: DatabaseConfig::DEFAULT_QUEUE_LIMIT,
    connectTimeout: DatabaseConfig::DEFAULT_CONNECT_TIMEOUT,
    readTimeout: DatabaseConfig::DEFAULT_READ_TIMEOUT,
    socket: "",
    ssl: new MysqlSsl(ca: "/etc/ssl/ca.pem", cert: "", key: "", verify: true),
    initCommands: ["SET time_zone = '+00:00'"],
    debugLog: false
);

$db = Database::create($this, $config);
```

Notes:

- A relative SQLite path given to `DatabaseConfig::sqlite()` is **not** resolved against the plugin data folder. Only
  the YAML section is. Pass `$this->getDataFolder() . "data.sqlite"`.
- `Database::createDirect($config)` runs every query synchronously on the calling thread and has no tick flush.
  It is meant for tests and tools. `DatabaseConfig::sqlite(":memory:")` gives a throw-away database. See
  [Entities](entities.md#testing-your-plugin).
- Constants: `DatabaseConfig::MAX_WORKERS` (16), `DEFAULT_QUEUE_LIMIT`, `DEFAULT_CONNECT_TIMEOUT`,
  `DEFAULT_READ_TIMEOUT`.

## SQLite settings that libdb applies

Every SQLite connection runs with `foreign_keys = ON`, a 5 second busy timeout, `temp_store = MEMORY` and
`cache_size = -16000` (a negative number is in KiB: a page cache of about 16 MB per connection). A file
database also gets `journal_mode = WAL` and `synchronous = NORMAL`: after a process crash nothing that was committed
is lost, but a power loss can lose the last few commits (never the integrity of the file); see
[what survives what](mysql.md#sqlite-what-survives-what).

## MySQL connection settings that libdb applies

Every connection sets the character set `utf8mb4` and then runs your `init-commands` in order. They run again on every
reconnect. If one of them fails, the connection fails with an `SqlException` ("Failed to connect to MySQL: ...") that
names the error, so a typo in `init-commands` is found at start. libdb does not set `sql_mode` or `time_zone`: dates
of entities are stored as unix milliseconds and do not depend on the time zone. Tables are created as `InnoDB` with
`utf8mb4`, and text columns with an explicit collation ([Schema](schema.md#text-and-collation)).

Which server and SQLite versions work: [Compatibility](compatibility.md).

## Next

- Properties, attributes and what is sent when: [Entities](entities.md)
- The MySQL server side (idle timeouts, packet size, failover, proxies) and SQLite durability: [Operating on MySQL and SQLite](mysql.md)
- Troubleshooting a failed start: [Errors](errors.md)
- Watching queue sizes and slow queries: [Observability](observability.md)
