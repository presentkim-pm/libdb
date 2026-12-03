# Performance

What libdb costs, measured, and how to size it. The numbers come from `tools/benchmark.php`, which you can run yourself
(`php tools/benchmark.php`). They are **indicative**: they show the cost of libdb on top of SQLite on one machine, and
how scenarios compare with each other. They are not a promise, and they do not include the things that dominate on a
real server: the hand-over between the main thread and a worker thread, and on MySQL the network round trip. The
hand-over is measured separately, on a real server, in [On a real server (threaded)](#on-a-real-server-threaded).

## How it was measured

The numbers are copied from the CI log of the commit that added them (steps "Benchmark (SQLite)" and "Benchmark (MySQL)"
of `.github/workflows/ci.yml`), on GitHub-hosted runners:

- SQLite: AMD EPYC 7763, Linux, PHP 8.4.28 CLI without opcache or JIT, SQLite 3.46.1. `php tools/benchmark.php`:
  a table of 10 000 rows (`id` primary key, `name` unique, `coins` indexed, `score` not indexed), each scenario run
  7 times, median shown. Two setups: `:memory:` and a file in WAL mode with `synchronous = NORMAL` (which libdb sets).
- MySQL: Intel Xeon Platinum 8573C, PHP 8.4.28, MySQL 8.4.13 in a Docker service on the same runner, one connection.
  `php tools/benchmark.php --mysql --quick`: the same scenarios on a 1000-row table.
- **Two PHP builds are in play.** The tables above come from the unit jobs, which use the PHP that `shivammathur/setup-php`
  installs (8.4.28 at the time of the run; the patch version is not pinned). The real-server section below comes from the
  PocketMine binary, PHP 8.4.16, pinned by `php-build-524`. Compare numbers only within one section.
- `Database::createDirect()`: queries run in the calling thread, so the numbers are the library plus the database, with
  no thread hand-over. On a real server the main thread does not wait for them (the work runs on worker threads), but
  each awaited result has to cross from the worker to the server thread: immediately on an idle server, at most one tick
  (about 50 ms) later in the worst case, see [the latency of a real server](#what-the-table-does-not-include-the-latency-of-a-real-server).

## Results

Every row says how many rows its scenario touches, and the columns do **not** all use the same table size: SQLite has a
table of 10 000 rows and MySQL a table of 1000 rows (the MySQL run uses `--quick`), so compare a row across the columns only
where it is a per-row number or says the same count. A row with a scan or a `findAll()` names its row count in each cell.

| Scenario | SQLite `:memory:` (10 000-row table) | SQLite file, WAL (10 000-row table) | MySQL 8.4 (1000-row table) |
|---|---|---|---|
| `findById`, entity already loaded (identity map hit) | 2.1 us | 2.1 us | 1.7 us |
| `findById`, row not loaded (query and hydrate) | 17.7 us | 23.8 us | 219 us |
| `findById`, no such row | 10.3 us | 15.1 us | 201 us |
| 1000 entities changed, one flush | 6.2 ms (6.2 us each) | 6.3 ms (6.3 us each) | 13.6 ms (13.6 us each) |
| 1000 `persist()` calls, one flush | 6.2 ms (6.2 us each) | 6.4 ms (6.4 us each) | 217 ms (217 us each) |
| DSL `select` by an indexed column, 20 rows | 36.7 us | 42.4 us | 243 us |
| `raw()` select by an indexed column, 20 rows | 42.1 us | 47.6 us | 222 us |
| `findBy` on an indexed property, 20 entities | 103 us | 109 us | 269 us |
| `findBy` on a property without an index (full scan) | 777 us (scans 10 000 rows) | 795 us (scans 10 000 rows) | 729 us (scans 1000 rows: ten times fewer rows, and each query pays a network round trip) |
| `findAll()` into entities | 68 ms (10 000 rows, 6.8 us each) | 67 ms (10 000 rows, 6.7 us each) | 16.9 ms (1000 rows, 16.9 us each) |

### What the table does not include: the latency of a real server

Every number above is the library plus the database. On a real server each awaited result also crosses from the worker
thread to the server thread. That is measured in [the next section](#on-a-real-server-threaded). What the code does, so
that you can read those numbers:

- A worker that has an answer puts it in a shared array and calls `wakeupSleeper()` on its notifier
  (`SqlWorker::onRun()`). The server thread runs the callbacks of the answers (`ThreadedExecutor::collect()`) when the
  tick sleeper processes its notifications: PocketMine does that in `sleepUntil()`, the wait at the end of every tick,
  and the wait is interrupted by a notification. So **a server that is idle between ticks delivers the answer
  immediately** after the worker finished, and `yield from` continues in that same moment, on the server thread.
- A server that is **in the middle of a tick** (a busy tick) delivers the answer when that tick ends. An awaited result
  therefore arrives **at most one tick after it was ready: about 50 ms at 20 TPS**, and later on a server whose ticks
  run long, because the answer waits behind the tick that is running. The same is true in the other direction for
  libdb's own entity flush: the tick flush is a task that runs at the start of the next tick, so a change reaches the
  worker within one tick ([Entities](entities.md#when-is-sql-sent), "The tick flush").
- Add the time of the statement itself (the table above, plus the network on MySQL). A `findById` that is not loaded
  yet therefore takes about "its query time" when the server is idle and up to "its query time plus 50 ms" in the worst case when the
  tick is busy. Several `yield from` in a row pay this once each: five sequential queries in one command are five
  hand-overs. Start independent queries together instead (`Await::all()` of await-generator), or use one `transaction()`.
- Measure your own: log `microtime(true)` before a `yield from` and after, in a command, on your server, and watch it
  with `onSlowQuery()` ([Observability](observability.md#slow-queries)), which times a query from sending until its answer
  was read.

Memory: 10 000 loaded entities that you hold take about 12.5 MB (about 1300 bytes each, with 4 properties). When nothing
refers to them any more they cost nothing: the run ended at the same memory as before the load (+0.02 MB).

Why `persist()` is so much slower on MySQL: on SQLite new entities of the same shape share one multi-row INSERT, but on
MySQL each auto-increment entity is its own INSERT inside the same batch, because MySQL 8's default
`innodb_autoinc_lock_mode = 2` does not promise consecutive ids for a multi-row INSERT, and libdb has to know each new id.
It is still one round trip to the worker and one transaction; the cost is the server executing 1000 statements. For a bulk
import on MySQL, use `$db->batchInsert()` (DSL) and read the ids back afterwards if you need them.

Each number is one run, with no variance (min, max or repeat count) recorded: **a known limitation**, because CI runs the benchmark once per job on a shared VM. Runner machines differ from run to run and these are shared VMs: re-run `php tools/benchmark.php` (and `--mysql` with
the `LIBDB_MYSQL_*` variables set) on your own hardware before you decide anything close.

## On a real server (threaded)

Measured on a real Axolotl-PM 5.51.3 server with `pmmpthread` by `tests/server/run.sh` (the CI job "Real server
(PocketMine, PHP 8.4)"; the versions of all inputs are pinned, see [Compatibility](compatibility.md#exact-versions-that-ci-runs)), opcache on and JIT off: `Database::create()` with worker threads, the plugin in `tests/server/plugin`, an otherwise idle server
(no players), the shaded build. Round trip: 200 awaited `SELECT value FROM counter WHERE id = 1` one after the other, from
the call to the result in the server thread (the first 20 are left out as warm-up). Flush: 1000 entities of
`final class Counter` (`id`, `value`).

These numbers come from the CI job "Real server (PocketMine, PHP 8.4)" (step "Run the server with the shaded plugin", markdown
table in its log): GitHub-hosted runner, PHP 8.4.16 ZTS (the PocketMine PM5 binary) with `pmmpthread`, MySQL 8.4 as a
Docker service on the same runner (a different PHP build from the tables above, see "How it was measured"). Runner machines differ from run to run, so read them as orders of magnitude.

| Measurement (idle server) | SQLite (1 worker) | MySQL 8.4 (3 workers) |
|---|---|---|
| Awaited `SELECT`, median | 0.057 ms | 0.258 ms |
| Awaited `SELECT`, 95th percentile | 0.070 ms | 0.285 ms |
| Awaited `SELECT`, slowest of 200 | 0.098 ms | 0.325 ms |
| `flush()` of 1000 new entities (call to done) | 5.5 ms | 8.9 ms |
| `flush()` of 1000 changed entities (call to done) | 14.7 ms | 10.5 ms |
| 1000 changed entities, left to the tick flush: until a raw `SELECT` on the next tick sees all of them | 13 ms, 1 tick | 65 ms, 2 ticks |

What this says:

- **The hand-over is cheap when the server is idle.** An awaited query costs the statement plus a few hundredths of a
  millisecond for the trip to the worker thread and back: the worker wakes the server's sleeper, and the server runs your `yield from`
  immediately. This is the best case. On a busy server the answer waits for the tick that is running, up to one tick
  (about 50 ms), as explained [above](#what-the-table-does-not-include-the-latency-of-a-real-server); the
  [next section](#on-a-busy-server) measures that.
- **A flush of 1000 changed entities is about 10 to 15 ms from the call to the answer.** The SQLite
  numbers of the table above (about 6 ms) are the same work without the thread: the thread adds serialising the batch
  and the hand-over. Either way it runs on a worker thread, not in your tick.
- **The tick flush sends the changes within one tick.** The last row is dominated by the tick: it includes the wait
  for the next tick (the delayed task of the test) and one more `SELECT` after the flush ran; it says that the changes were
  in the database one or two ticks after they were made, which is what [Entities](entities.md#when-is-sql-sent) promises.

### On a busy server

The same plugin (`tests/server/plugin`) repeats the measurement while a repeating task **busy-waits 40 ms in every tick**,
like a server whose tick is mostly taken by other plugins or by a world that is busy (the tick still ends at about 50 ms,
so the server runs near 20 TPS but has only 10 ms of idle time). Two things are measured:

- **Awaited `SELECT` from inside the busy tick.** The task sends one `SELECT` at the start of the tick (the worst place:
  the answer is ready after the statement time, and has to wait for the tick to end), and the time from the call to the
  `yield from` that continues is taken. 75 samples.
- **Tick flush.** 1000 entities are changed, nothing else is done, and a `SELECT` each tick asks when all of them
  are in the database.

Run with opcache on (the PocketMine PM5 binary ships it; `tests/server/run.sh` keeps it enabled, JIT off as the binary
sets it) and recorded in the header line of the result: `opcache on, JIT off`. `LIBDB_JIT=tracing tests/server/run.sh`
runs the same with the JIT on.

From the same CI job and run as the idle table (`mysql:8.4` service, pinned inputs, opcache on, JIT off). Mean tick
length with the load: 50.4 ms.

| Measurement (busy server) | SQLite (1 worker) | MySQL 8.4 (3 workers) |
|---|---|---|
| Awaited `SELECT` sent in a busy tick, median | 40.2 ms | 40.2 ms |
| Awaited `SELECT` sent in a busy tick, 95th percentile | 51.3 ms | 40.2 ms |
| Awaited `SELECT` sent in a busy tick, slowest of 75 | 63.0 ms | 40.3 ms |
| 1000 changed entities, left to the tick flush: until a raw `SELECT` sees all of them | 49 ms, 1 tick | 98 ms, 2 ticks |
| *(idle server, same run, for comparison)* awaited `SELECT`, median | 0.057 ms | 0.258 ms |

What this says:

- **On a busy tick the wait is the rest of the tick, not libdb.** The `SELECT` itself takes 0.1 to 0.2 ms; the answer
  arrives when the running tick ends, so an awaited query that is sent early in a tick that keeps the server busy for
  40 ms costs about 40 ms. That is the "at most one tick" of the section above, now measured, and it is the same on SQLite
  and MySQL. A query sent at the *end* of a busy tick (from code that runs after the slow part) is back as fast as on an
  idle server. The consequence for your code: do not count on a `yield from` returning before the end of the current tick,
  and start independent queries together so that their waits overlap.
- **The tick flush is not slowed by the load.** The changes are sent by the flush task of the next tick
  and are in the database one or two ticks later, the same as on the idle server; the slow tick only moves those ticks.

### Network latency to MySQL

The CI numbers come from a MySQL on the same host (a round trip of well under a millisecond). libdb does not hide the
network: every statement is one round trip from the worker thread to MySQL. The server thread never waits for it, but
each **awaited** result does. With `rtt` as the network round trip between the server and MySQL:

```
awaited query        ~ statement time + rtt                    (+ the hand-over: <= 1 tick on a busy server)
a batch of n statements (one flush, one transaction)
                     ~ n * (statement time + rtt) + 2 * rtt    (BEGIN and COMMIT)
```

What counts as a statement in a flush: an `UPDATE` batch of changed entities is one statement per group of up to 200
entities that changed the same columns, so 1000 changed entities are about 5 statements. **On MySQL each new entity with
a generated id is its own INSERT** (see above), so 1000 `persist()` calls are 1000 statements. Take the 217 us of the
table above (a same-host round trip is inside it): on a LAN with `rtt` = 0.5 ms the 1000 inserts take about
1000 * (0.2 + 0.5) = 0.7 s, and with `rtt` = 20 ms about 20 s. They run on a worker thread, not in your tick, but the
data is that much later in the database, and a transaction (or `close()` on shutdown) holds a worker for that long. Cures
that work at any `rtt`: `batchInsert()` (500 rows per statement), entities with a given id (the multi-row INSERT of the
flush applies when libdb does not have to read back generated ids), and fewer awaited queries in a row. Also keep MySQL
in the same data centre as the server: 20 ms per awaited `findById` is visible to a player.

**Known limitation:** nothing here was measured over a real network. The CI jobs run MySQL on the same host as the server, and a job that adds delay (`tc netem`) needs network privileges that shared runners do not give, so the formulas are arithmetic on the measured same-host numbers, not a measurement. To see your own value, run `ping` to the database host and use the
formulas, or use `onSlowQuery()` ([Observability](observability.md#slow-queries)), which times a query from sending until its answer was read.

## What the numbers say

- **Hits are almost free, queries are not.** An entity that is loaded answers `findById` in about a microsecond. Anything
  that has to ask the database costs ten times as much on SQLite, and on MySQL about 0.2 ms here (one round trip on the same
  machine; more over a network) plus the thread hand-over. Keep what you read often in a variable or let the identity map hold it (see
  below), and query for the rest.
- **Writes are batched for you.** A thousand changed entities are one flush: one batch, one transaction, about 6 ms
  here. A thousand `persist()` calls become multi-row INSERTs on SQLite (500 rows per statement at most) and one INSERT per
  entity in the same batch on MySQL (see above). Do not `save()` in a loop
  and wait for each result: change or persist the entities, then yield once (`$repo->flush()` or let the tick flush do it).
  Waiting per entity costs one round trip each.
- **An index is the difference between microseconds and a scan.** `findBy` on an indexed property returns in tens of
  microseconds; on a property without an index it reads every row (about 0.8 ms for 10 000 rows on SQLite here, and growing
  with the table). Put `#[Index]` on every property you search by, or search through the DSL on columns that have one.
- **`findAll()` loads the whole table.** About 7 us per row on SQLite (17 us on MySQL), and memory for every entity you keep. Use it for
  small tables (settings, ranks), and `findBy(..., limit: N)`, `where(...)->limit()` or an aggregate for the rest.
- **The DSL and raw SQL cost about the same.** The builders add a few microseconds to compile the statement; the
  database does the rest. Pick by readability. Raw SQL has no entity overhead, so for a read that you only
  display (a leaderboard), `select`/`raw` rows are cheaper than hydrating entities.

## Sizing `worker-limit` (MySQL)

Each worker is one thread with one MySQL connection (SQLite always has exactly one). A worker runs one statement at a time, so
the rough throughput of the pool is `workers / latency per statement`: with 1 ms per statement, 2 workers can
finish about 2000 statements per second, whatever the CPU does.

- **Start with the default (2) and raise it only if you see queries waiting.** `getStats()` shows them
  (`queuedQueries`, and `workerLoad` per worker); when `queuedQueries` is regularly above zero at busy times, add workers. For most plugins 2 to 4 is enough, because a flush
  is one batch, not one statement per entity.
- **Keep the sum over all servers below the `max_connections` of MySQL** (default 151), with room for your backups and
  admin tools. Ten servers with 8 workers each is 80 connections.
- **A transaction takes one worker for as long as it runs.** With `worker-limit: 2`, a long transaction leaves one worker for
  everything else, and two at once leave none: the rest waits (or fails with the queue limit). Have more workers than
  transactions that can run at the same time, and keep transaction bodies short: no waiting for players inside.
- **More workers do not make one batch faster.** The batches of one flush, and the statements of one coroutine, run in order.
  More workers help when many different things ask at once (many players joining).
- **`queue-limit` (default 10 000) is the safety net, not a tuning knob.** When MySQL is down or stuck, queries pile up in
  memory; beyond the limit they fail at once with a `SqlException`. Lower it if you prefer to fail early.
- The upper limit is 16. Beyond that, the database is the bottleneck, not the pool.

SQLite has one connection, so reads wait behind writes. That is fine for a single server (the numbers above are all one
connection); if SQLite becomes the bottleneck, move to MySQL rather than adding workers.

## Batch sizes

- **Entity flush:** inserts of the same shape share one multi-row INSERT, up to 500 rows and 30 000 parameters per
  statement (999 on SQLite before 3.32, see below). **On MySQL this does not apply to entities with a generated id**
  (`#[AutoIncrement]` left unset): each is one INSERT, in the same batch; updates of entities that changed the same columns are grouped (on MySQL) in groups of 200. You do not
  choose these numbers.
- **`batchInsert()` (DSL):** the same limit, 500 rows per statement. Pass any number of items; it splits them. All
  rows must set the same columns.
- **The parameter limit of the database is respected.** A statement takes 65 535 parameters on MySQL, 32 766 on SQLite
  3.32 and newer and **999 on SQLite 3.24 to 3.31** (Ubuntu 20.04 ships 3.31). libdb reads `SQLite3::version()` when it
  opens a SQLite database and caps its own statements: a 500-row INSERT of 5 columns is 2 500 parameters, so on an old
  SQLite it becomes 199 rows per statement, and a grouped `UPDATE` and the lookup of rows after a rejected `UPDATE` are
  split the same way. Fewer rows per statement are more statements in the same batch, so an old SQLite is a little
  slower for a big flush; it does not fail. `ParamLimitTest` proves the splitting with a simulated limit. A SQLite that
  was compiled with another `SQLITE_MAX_VARIABLE_NUMBER` is not detected.
- **`inList()` and `IN (:ids)`:** every value is a bound parameter, and libdb does **not** split your list. Split lists
  of more than 900 values yourself if the server may run SQLite before 3.32, and lists of tens of thousands into chunks
  of a few thousand anywhere.
- **Per tick:** a flush that holds many thousands of changes is one batch in one transaction, so it holds the locks of
  every row it touches until it ends. If you generate more than a few thousand changes at once (a world import, a
  mass reward), save them in slices, `yield from $repo->flush()` between them, so that other servers' locks are not held for seconds.

## The identity map and memory

The identity map (the "same row is the same object" rule) holds entities with **weak references**. An entity that no
code refers to any more is freed as soon as the last reference goes (or at the next garbage collection, when it sits in a reference cycle), even though it was loaded from the database.
There is no cache to size and nothing to evict for memory's sake:

- An entity you hold (in a player's session, in a property of your plugin) stays loaded, and `findById` answers from memory.
- An entity you do not hold is read from the database again the next time.
- Entities with unsent changes are kept by the flush queue until they are written, so a change is never lost because nobody
  refers to the object.
- To keep data cached for the lifetime of a player, hold the entity yourself (an array indexed by player name) and
  `evict()` it in the quit handler, as the examples do. To let the garbage collector decide, hold nothing.

Roughly 1.3 KB per entity with four properties (more for long strings and JSON), so 10 000 held entities are about
13 MB.

## Things that look fast and are not

- Calling `findById` for a row that does not exist, in a loop (for example for every name typed): each call is a query.
- `count()` on a big table without a criterion on an indexed property: it counts rows.
- `findBy` with an `orderBy` on a property without an index, with a limit: the database still sorts the whole result.
- A huge `offset`: the skipped rows are still read. Page with a condition on an indexed key (`id > last seen`) instead.
- Saving one entity at a time with `yield from $repo->save($e)` for many entities: one round trip each.

## Reproducing

```
php tools/benchmark.php                  # SQLite, full run, about 10 seconds, prints markdown
php tools/benchmark.php --quick          # 1000 rows, a few seconds
php tools/benchmark.php --mysql          # the same scenarios on MySQL (add --quick for a short run)
```

The script is `tools/benchmark.php`. SQLite mode needs the Composer autoloader and ext-sqlite3. `--mysql` needs ext-mysqli
and the server that the `LIBDB_MYSQL_HOST`, `LIBDB_MYSQL_USER`, `LIBDB_MYSQL_PASSWORD` and `LIBDB_MYSQL_SCHEMA`
environment variables name (the defaults are `127.0.0.1`, `root`, empty and `libdb_test`, as in the test suite). It drops
and creates a table `bench_players` in that schema. The MySQL numbers include the network round trip, and still not the
thread hand-over of a real server.
