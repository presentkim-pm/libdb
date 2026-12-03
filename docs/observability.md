# Observability

**What you will learn:** how to see what libdb is doing: the statistics snapshot, the slow query hook, the error hook and
the debug log, and how libdb keeps its own log output quiet.

## Statistics

```php
$stats = $db->getStats();   // DatabaseStats, a snapshot
echo $stats->queuedQueries, " waiting, ", $stats->inFlightQueries, " running on ", count($stats->workerLoad), " workers\n";
echo $stats->dirtyEntities, " changed, ", $stats->pendingEntities, " new entities\n";
echo $stats->flushCount, " flushes, ", round($stats->averageFlushMs, 1), " ms on average, last error: ", $stats->lastError ?? "none", "\n";
```

`DatabaseStats` has these read-only properties. It is meant for a status command, a metrics exporter or a log line when
the server lags.

| Property | Type | Meaning |
|----------|------|---------|
| `queuedQueries` | int | queries that wait in the server for a free connection |
| `inFlightQueries` | int | queries that were sent to a worker and have not answered yet |
| `workerLoad` | list&lt;int&gt; | queries in flight for each worker (connection) |
| `dirtyEntities` | int | loaded entities with changes that are not written yet |
| `pendingEntities` | int | entities that wait for an INSERT or a DELETE, or whose write is on its way |
| `stuckEntities` | int | kept for compatibility. A rejected UPDATE is reverted and does not stay stuck, so this is always 0 |
| `queriesRun` | int | queries that finished (successfully or not) since the database opened |
| `queriesFailed` | int | queries that finished with an error |
| `flushCount` | int | entity flushes since the database opened |
| `averageFlushMs` | float | the average time of a flush, in milliseconds |
| `lastError` | ?string | the last failure as `ClassName: message`, `null` if there was none |
| `lastErrorAt` | ?float | when it happened, as a unix timestamp |

Rising `queuedQueries` or `dirtyEntities` means the database does not keep up. A growing `queriesFailed` with the same
`lastError` is the first thing to read when something is wrong.

## Slow queries

```php
// every query that took 50 ms or more, from sending it until its answer was read (waiting for a connection counts)
$db->onSlowQuery(50.0, function(string $sql, float $ms) : void{
    $this->getLogger()->warning(sprintf("slow query (%.0f ms): %s", $ms, $sql));
});
```

The handler gets the SQL (the first statement, and `(+N more)` for a batch) and the time in milliseconds. It runs on the
server thread. Setting it again replaces the earlier handler. A handler that throws is logged and does not disturb the
query. The time includes the wait for a free connection, so a long time with a fast statement means the pool is busy
([`worker-limit`](configuration.md#sizing-worker-limit)).

## Errors that nobody awaits

```php
// the flush of a tick, a flush that a finder started, a query without an error callback
$db->onError(function(\kim\present\libdb\DatabaseException $e) : void{
    $this->getLogger()->emergency("database trouble: " . $e->getMessage());
});
```

Use it to alert, count, or keep a copy of the entities that were dropped. You may add several handlers. What you get is
described in [Errors](errors.md#when-a-flush-fails).

## Log output

- The failures above are logged anyway, at most once every 30 seconds for the same message (the next line says how often it
  repeated), so a database that is down does not write a stack trace every second.
- `debug-log: true` in the config logs every query with its time:
  `[libdb] 0.42 ms: SELECT ...`, or `[libdb] 0.42 ms FAILED: SELECT ...` for a failed one. Switch it on to look for a problem and off again,
  it is a line per query.
- `SqlException::getMessage()` ends with a short excerpt of the SQL (`... [SQL: SELECT ...]`, at most 120 characters).
  `getDriverMessage()` is the message of the driver alone, and `getSql()` the full statement.
- libdb warns when it replaces a crashed worker thread.

## Next

- Settings that affect these numbers: [Configuration](configuration.md)
- What the errors mean: [Errors](errors.md)
