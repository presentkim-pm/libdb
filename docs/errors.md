# Errors

**What you will learn:** which exception libdb throws for which problem, which one to catch, what a failed entity flush
does to your objects, what "transient" and "outcome unknown" mean, and what happens to pending work when the server
shuts down.

## The hierarchy

Every failure that libdb reports extends the abstract `DatabaseException`, the one type to catch.

```
\RuntimeException
 └─ DatabaseException (abstract)
     ├─ SqlException                a statement was rejected, or the connection or worker failed
     ├─ EntityFlushException        entities could not be written. It names them
     ├─ StaleEntityException        a #[Version] row had changed; the entity was reloaded
     ├─ EntityRowMissingException   the row of an entity was deleted
     ├─ DatabaseClosedException     work sent to a closed database, or still queued when it closed
     └─ SchemaMismatchException     a table does not have the columns of its definition

\InvalidArgumentException   you passed something wrong: a config key, a criterion, a value of the wrong type
\LogicException             you used the API wrongly: see below
```

A flush with a single failure of the `#[Version]` or missing-row kind throws the specific exception
(`StaleEntityException`, `EntityRowMissingException`). A flush with several failures throws an `EntityFlushException` that
lists them all.

`InvalidArgumentException` and `LogicException` are programming errors. Fix the code, do not catch them in production
code. The common `LogicException`s:

- using `$db` (or another repository, `flush()`, a finder) inside a `transaction()` body, or a nested `transaction()`;
- using `$tx` after its transaction ended;
- changing a **detached** entity (removed, evicted, from a closed database);
- persisting an entity that is already stored, or into a second repository;
- `evict()` of an entity with unsent changes (`save()` first or `force: true`);
- a class that cannot be mapped to a table (no `#[Id]`, an unsupported type, ...), the first time it is used;
- `update()` or `delete()` without `where()` (say `->all()` on purpose).

## Which call throws what

| Call | Throws (as `DatabaseException`) | Other |
|------|-----------|-------|
| `Database::create()` | | `InvalidArgumentException` for a bad config section |
| `Database::createDirect()` | `SqlException` if the connection cannot be made | |
| any query: `select()`, `raw()`, `named()`, `execute()`... | `SqlException`, `DatabaseClosedException` | `InvalidArgumentException` for placeholders that do not match |
| `transaction()` | `SqlException` (`BEGIN`, `COMMIT`), `DatabaseClosedException`, and whatever your body throws | `LogicException` if called from a transaction body |
| `migrate()` | `SqlException` | `InvalidArgumentException` if a version is below 1 |
| `createMissing()`, `createTable()`, `addMissingColumns()` | `SqlException`, `SchemaMismatchException` | |
| `findById`, `findBy`, `findOneBy`, `findAll`, `count`, `refresh`, `where()...fetchAll()` | `SqlException`, `DatabaseClosedException` | `InvalidArgumentException` for an unknown property or a value that does not fit |
| `findOrCreate` | `SqlException` | `InvalidArgumentException`, `LogicException` for a required property that is not set |
| `persist` | | `LogicException` (already stored, a required property not set) |
| `add`, `save`, `remove`, `flush` | `EntityFlushException`, `StaleEntityException`, `EntityRowMissingException`, `DatabaseClosedException` | `LogicException` |
| `deleteBy` | `SqlException` (the entities are attached again) | `InvalidArgumentException` (no criterion) |
| `waitAll()` | `EntityFlushException` | |
| `close()` | `EntityFlushException` | |

Exceptions of a generator are thrown at the `yield from`. `persist()`, `evict()` and the other methods that return no
generator throw at the call.

## `SqlException`

| Method | Meaning |
|--------|---------|
| `getMessage()` | the driver message, and a short excerpt of the SQL: `... [SQL: SELECT ...]` |
| `getDriverMessage()` | the message of the driver alone |
| `getSql()` | the statement that failed (empty if no query caused it) |
| `getErrorCode()` | the driver error number (SQLite result code, MySQL error number), or `null` |
| `isUniqueViolation()` | the statement hit a UNIQUE or primary key constraint: SQLite 2067, 1555 or 19 with a unique message, MySQL 1062. Use it to tell "name taken" from real failures |
| `isTransient()` | running the same work again later can succeed: SQLite "database is locked", MySQL lock timeout (1205), deadlock (1213), too many connections, server gone away, cannot connect, a worker that is not running |
| `isOutcomeUnknown()` | see below |

### Outcome unknown

`isOutcomeUnknown()` is true when the connection broke **while the server was working**: the statement may or may not
have been applied. A lost `COMMIT` is the typical case, and so is a statement that ran longer than `read-timeout`. It is
never also transient. **Never re-run such a statement blindly**: read the data first and decide. For an entity batch,
libdb already does the safe thing: an `INSERT` that may have gone through is dropped and named, never repeated; an
`UPDATE` is idempotent, so it is retried.

## When a flush fails

Entity changes go out in a batch (see [Entities](entities.md#when-is-sql-sent)). A batch is all or nothing. What happens to
a failed one depends on why it failed, and every failure names the entities in an `EntityFlushException`:

| Method | Entities that are |
|--------|-------------------|
| `getDroppedEntities()` | INSERTs (or DELETEs) that were rejected for good, or whose outcome is unknown |
| `getRevertedEntities()` | UPDATEs that were rejected for good. The entity has its last saved values back |
| `getQueuedEntities()` | failed for a temporary reason. libdb will send them again |
| `getStaleEntities()` | the row had another `#[Version]`. The entity was reloaded and your change dropped |
| `getMissingEntities()` | the row does not exist any more. The entity is detached |

`describeDropped()` and its siblings give the same lists as short texts such as `User{name="Steve"}`, for a log line. The
database error is the previous exception (`getPrevious()`), and `isUniqueViolation()` asks whether it was one.

**From `flush()`, `save()` and `add()`** you get it thrown. **The flush of the tick** logs it and gives it to your `onError()`
handlers. `close()` throws it for what could not be saved.

- The database **rejected** a statement (a duplicate name, say). libdb sends the statements one by one, so one bad row
  does not hold up the others.
  - A rejected `INSERT` is dropped: the object is a plain object again.
  - A rejected `UPDATE` is **reverted**: the entity gets the last saved values back (a `#[Counter]` loses the rejected
    delta) and is named in `getRevertedEntities()`. It never blocks later flushes or `close()`.
  - A rejected `DELETE` brings the removed entity back.
- An `UPDATE` that matched no row: the row was deleted, so the entity is detached and named in `getMissingEntities()`
  (`EntityRowMissingException` when it is the only failure). With `#[Version]` and an existing row of another version it
  is `StaleEntityException`.
- The failure was **temporary** (`isTransient()`). The batch is not split, also for `save()` and `add()`. New entities stay
  queued and changed ones stay unsaved (the exception says they will be retried), and libdb flushes again after
  **20 ticks, then 40, then 80, and never waits more than 100 ticks (5 seconds)**. A change made in the meantime does not
  wait that long: the next flush is at most one second after the failure, however much changes, so a database that is
  down is tried about once a second.
- An **internal error** (a `LogicException` of libdb or of the way it was used) is never treated as a rejected write: the
  entities are kept and sent again like after a temporary failure.
- The outcome is **unknown**: an INSERT that may have gone through is dropped and named, never repeated. An UPDATE is
  retried.

| Constant | Value |
|----------|-------|
| first retry | 20 ticks (1 s) |
| next retries | 40, then 80 ticks |
| longest wait | 100 ticks (5 s) |
| closest to a failure that a retry may be | 1 s |

Inside a transaction the batch is rolled back to where it started and the error is thrown to your body.

A typical way to react to a failure of the tick flush, where you hold the entity yourself:

```php
$db->onError(function(DatabaseException $e) : void{
    if($e instanceof EntityFlushException){
        foreach($e->getRevertedEntities() as $entity){
            // the change was rejected for good: tell the player, or log it
        }
        $this->getLogger()->warning(implode(", ", [...$e->describeDropped(), ...$e->describeReverted()]));
    }
});
```

## `onError()` and the log

`onError()` handlers receive the failures that nobody awaits: the flush of a tick, a flush that a finder started, a query
started with `$db->async()` without an error callback. They run on the server thread, and several can be registered. A
handler that throws is logged and does not disturb anything. The same failures are always logged too, at most once every
30 seconds for the same message (the next line says how often it repeated), so a database that is down does not write a
stack trace every second.

Only a database that was opened with `Database::create()` has such failures. A `createDirect()` database has no flush
of its own.

## Connection failures (MySQL)

- libdb reconnects once when the connection was already gone **before** a statement was sent (error 2006) and the
  connection was not inside a transaction. A connection lost *during* a statement (2013) is never retried, because the
  outcome is unknown.
- A connection lost inside a transaction aborts it: every later statement of that transaction fails, `COMMIT` fails, and
  the rollback that ends it does nothing (the server rolled it back already).
- A worker thread that crashes is noticed within half a second. Its running queries fail with `isOutcomeUnknown()`, a
  transaction on it is aborted, and the worker is replaced: at most 3 times in a row per connection, and a replacement that
  runs for ten minutes gives the connection its restarts back. After that the connection stays down and its queries fail
  with a transient `SqlException`.
- `queue-limit` ([Configuration](configuration.md#queue-limit)) turns an overfull queue into a transient `SqlException`.

## Shutdown

```php
protected function onDisable() : void{
    try{
        $this->db->close();
    }catch(EntityFlushException $e){
        $this->getLogger()->error("Not everything was saved: " . $e->getMessage());
    }
}
```

`close()`:

1. sends every unsaved entity change and new entity in one flush, and waits for it (with a second try if a temporary
   failure put work back in the queue);
2. waits for every running query. **This blocks the server thread**, for as long as the queries take (each is bounded by
   the MySQL timeouts, or 5 seconds on a SQLite lock). It is meant to run in `onDisable`;
3. closes the connections and detaches the loaded entities (they can still be read, but changing, persisting or
   saving one throws `DatabaseClosedException`);
4. fails everything that still waits for a connection, and everything started afterwards, with
   `DatabaseClosedException` ("The database is closed"): the same type for both;
5. throws `EntityFlushException` if some entities could not be saved, naming them. The database is closed anyway.

It is safe to call twice. `waitAll()` is the same wait without the closing: it flushes, then blocks until every query has
finished. Use it in tests, not in normal code.

Write something worth keeping before `onDisable` if you can: `yield from $repo->save($entity)` for important changes.

## Next

- Seeing what happens: [Observability](observability.md)
- Retrying a transaction: [Transactions](transactions.md#retrying)
- Reference for words: [Glossary](glossary.md)
