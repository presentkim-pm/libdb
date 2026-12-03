# Performance

> [!NOTE]
> **The numbers below were measured locally on PHP 8.3.6**, which libdb does not support, without opcache, and only on
> SQLite. They are kept as an indication of how the scenarios compare. The CI runs `php tools/benchmark.php` on PHP 8.4
> (step "Benchmark (SQLite)") and `php tools/benchmark.php --mysql --quick` against `mysql:8.4` (step "Benchmark
> (MySQL)"); their log holds the same markdown tables, to be pasted here to **replace** these numbers.

What libdb costs, measured, and how to size it. The numbers come from `tools/benchmark.php`, which you can run yourself
(`php tools/benchmark.php`). They are **indicative**: they show the cost of libdb on top of SQLite on one machine, and
how scenarios compare with each other. They are not a promise, and they do not include the things that dominate on a
real server: the hand-over between the main thread and a worker thread, and on MySQL the network round trip.

## How it was measured

- Machine: Intel Xeon @ 2.30 GHz (a virtual machine), Linux 6.18, PHP 8.3.6 CLI without opcache or JIT, SQLite 3.45.1.
  This is PHP 8.3, which is not a supported version: the numbers have not been re-measured on 8.4 yet (see the note at
  the top). Do not read "a real server is faster" into them.
- `Database::createDirect()`: queries run in the calling thread, so the numbers are the library plus SQLite, with no
  thread hand-over.
- A table of 10 000 rows (`id` primary key, `name` unique, `coins` indexed, `score` not indexed). Each scenario runs 7 times;
  the table shows the median.
- Two SQLite setups: `:memory:` and a file. A file database runs in WAL mode with `synchronous = NORMAL`, which libdb sets
  for you.

## Results

| Scenario | SQLite `:memory:` | SQLite file (WAL) |
|---|---|---|
| `findById`, entity already loaded (identity map hit) | 1.3 us | 1.7 us |
| `findById`, row not loaded (query and hydrate) | 11.0 us | 14.4 us |
| `findById`, no such row | 7.2 us | 10.4 us |
| 1000 entities changed, one flush | 5.4 ms (5.4 us each) | 10.4 ms (10.4 us each) |
| 1000 `persist()` calls, one flush (multi-row INSERT) | 4.4 ms (4.4 us each) | 8.9 ms (8.9 us each) |
| DSL `select` by an indexed column, 20 rows | 22.5 us | 31.2 us |
| `raw()` select by an indexed column, 20 rows | 26.1 us | 28.1 us |
| `findBy` on an indexed property, 20 entities | 83.1 us | 83.2 us |
| `findBy` on a property without an index, 10 000 rows | 596 us | 500 us |
| `findAll()`, 10 000 rows into entities | 103 ms (10.3 us each) | 80 ms (8.0 us each) |

Memory: 10 000 loaded entities that you hold take about 12.4 MB (about 1300 bytes each, with 4 properties). When nothing
refers to them any more they cost nothing: the run above ended at the same memory as before the load.

The same run in the repository's smoke mode (`--quick`) gives the same picture with a 1000-row table. Re-run the script on
your own hardware before you decide anything close.

## What the numbers say

- **Hits are almost free, queries are not.** An entity that is loaded answers `findById` in about a microsecond. Anything
  that has to ask the database costs ten times as much on SQLite, and on MySQL it costs one network round trip (usually
  0.2 to 1 ms) plus the thread hand-over. Keep what you read often in a variable or let the identity map hold it (see
  below), and query for the rest.
- **Writes are batched for you.** A thousand changed entities are one flush: one batch, one transaction, 5 to 10 ms
  here. A thousand `persist()` calls become multi-row INSERTs (500 rows per statement at most). Do not `save()` in a loop
  and wait for each result: change or persist the entities, then yield once (`$repo->flush()` or let the end of the tick do it).
  Waiting per entity costs one round trip each.
- **An index is the difference between microseconds and a scan.** `findBy` on an indexed property returns in tens of
  microseconds; on a property without an index it reads every row (0.5 to 0.6 ms for 10 000 rows here, and growing
  with the table). Put `#[Index]` on every property you search by, or search through the DSL on columns that have one.
- **`findAll()` loads the whole table.** About 8 to 10 us per row, and memory for every entity you keep. Use it for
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
  statement; updates of entities that changed the same columns are grouped (on MySQL) in groups of 200. You do not
  choose these numbers.
- **`batchInsert()` (DSL):** the same limit, 500 rows per statement. Pass any number of items; it splits them. All
  rows must set the same columns.
- **`inList()` and `IN (:ids)`:** every value is a bound parameter, and the database allows 32 766 (SQLite) or 65 535
  (MySQL) per statement. Split lists of tens of thousands into chunks of a few thousand.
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
