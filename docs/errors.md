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
     ├─ SchemaMismatchException     a table does not have the columns of its definition
     └─ MigrationLockException      migrate() could not get or keep the MySQL lock of another server's migration

\InvalidArgumentException   you passed something wrong: a config key, a criterion, a value of the wrong type
\LogicException             you used the API wrongly: see below
```

A flush with a single failure of the `#[Version]` or missing-row kind throws the specific exception
(`StaleEntityException`, `EntityRowMissingException`). A flush with several failures throws an `EntityFlushException` that
lists them all.

`InvalidArgumentException` and `LogicException` are programming errors. Fix the code, do not catch them in production
code. The common `LogicException`s:

- using `$db` (or another repository, `flush()`, a finder) inside a `transaction()` body when that would have to wait for
  the transaction, or **any** `$db->transaction()` inside a `transaction()` body (it always throws, even when a second
  connection is free), see [Transactions](transactions.md);
- using `$tx` after its transaction ended;
- changing a **detached** entity (removed, evicted, vanished). Changing an entity of a **closed** database is not one of them: it throws `DatabaseClosedException`, a `RuntimeException`;
- persisting an entity that is already stored, or into a second repository;
- `evict()` of an entity with unsent changes (`save()` first or `force: true`);
- a class that cannot be mapped to a table (no `#[Id]`, an unsupported type, ...), the first time it is used;
- `update()` or `delete()` without `where()` (say `->all()` on purpose).

## Which call throws what

| Call | Throws (as `DatabaseException`) | Other |
|------|-----------|-------|
| `Database::create()` | | `InvalidArgumentException` for a bad config section. It does not connect: a wrong password or an unreachable host is reported by the first query, see [below](#where-a-bad-config-or-connection-shows-up) |
| `Database::createDirect()` | `SqlException` if the connection cannot be made | |
| any query: `select()`, `raw()`, `named()`, `execute()`... | `SqlException`, `DatabaseClosedException` | `InvalidArgumentException` for placeholders that do not match |
| `transaction()` | `SqlException` (`BEGIN`, `COMMIT`), `DatabaseClosedException`, and whatever your body throws. **Also, after the body returned and before `COMMIT`:** `EntityFlushException` or `StaleEntityException` from the entity batch (the transaction is rolled back first). They are thrown from `transaction()` itself, not into the body | `LogicException` if called from a transaction body |
| `migrate()` | `SqlException`, `MigrationLockException` (MySQL: the lock is held by another server longer than `lockTimeout`, or was lost) | `InvalidArgumentException` if a version is below 1 or the timeout is negative |
| `createMissing()`, `createTable()`, `addMissingColumns()` | `SqlException`, `SchemaMismatchException` | |
| `findById`, `findBy`, `findOneBy`, `findAll`, `count`, `refresh`, `where()...fetchAll()` | `SqlException`, `DatabaseClosedException` | `InvalidArgumentException` for an unknown property or a value that does not fit |
| `findOrCreate` | `SqlException`, `DatabaseClosedException` | `InvalidArgumentException`, `LogicException` for a required property that is not set |
| `persist` | `DatabaseClosedException` (thrown at the call: the database is closed) | `LogicException` (already stored, a required property not set) |
| `add`, `save`, `remove`, `flush` | `EntityFlushException`, `StaleEntityException`, `EntityRowMissingException`, `DatabaseClosedException` | `LogicException` |
| `deleteBy` | `SqlException` (the entities are attached again) | `InvalidArgumentException` (no criterion) |
| `waitAll()` | `DatabaseException`: the failure that stopped the last flush, usually an `EntityFlushException`, thrown after everything else has finished | |
| `close()` | `DatabaseException`: an `EntityFlushException` naming the entities that could not be saved, or the failure that stopped the last flush. Never `DatabaseClosedException`: a second `close()` does nothing | |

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
| `isTransient()` | running the same work again later can succeed. The exact list is in [the table below](#error-codes-at-a-glance) |
| `isOutcomeUnknown()` | see below |

### Outcome unknown

`isOutcomeUnknown()` is true when the connection broke **while the server was working**: the statement may or may not
have been applied. A lost `COMMIT` is the typical case, and so is a statement that ran longer than `read-timeout`. It is
never also transient. (Keep `read-timeout` above MySQL's `innodb_lock_wait_timeout`: with the default of 60 s against the 50 s of
the server, a lock wait ends as the transient error 1205. With a `read-timeout` **below** the lock wait the client gives up
first, and an ordinary lock wait becomes an outcome-unknown loss, see [Operating on MySQL](mysql.md#lock-waits-against-read-timeout).) **Never re-run such a statement blindly**: read the data first and decide. For an entity batch,
libdb already does the safe thing: an `INSERT` that may have gone through is dropped and named, never repeated; an
`UPDATE` of plain columns is idempotent (it sets the same values again), so it is retried; an `UPDATE` of an entity with
`#[Counter]` or `#[Version]` is **not** retried, see [below](#an-unknown-outcome-for-counters-and-versions).

The same rule holds for a raw statement after error 2006 or 4031 ("server has gone away"): the number alone does not
prove that the statement was never sent, so a **write** that finds a dead connection fails with `isOutcomeUnknown()`
instead of being run again. Only a `SELECT` outside a transaction is run again, once. A connection that was idle for more
than 10 seconds is probed with a statement of libdb's own first, so a dead idle connection is replaced before your write
is sent at all, see [Operating on MySQL](mysql.md#idle-connections-and-wait_timeout).

## Error codes at a glance

One table for every classification. `getErrorCode()` is the driver number, or a string for libdb's own failures. The
columns are the answers of `isTransient()`, `isOutcomeUnknown()` and `isUniqueViolation()`, and whether a MySQL
transaction is poisoned (every later statement and the `COMMIT` fail until it ends).

| Code | Database | Meaning | Transient | Outcome unknown | Unique violation | Poisons a transaction |
|------|----------|---------|:---------:|:---------------:|:----------------:|:---------------------:|
| 5, 6 (and their extended codes, such as 261) | SQLite | database or table is locked (another process holds the file longer than the 5 s busy timeout) | yes | no | no | no |
| 2067, 1555 | SQLite | UNIQUE or PRIMARY KEY constraint | no | no | **yes** | no |
| 19 | SQLite | constraint failed; a unique violation when the message says UNIQUE or PRIMARY KEY | no | no | when the message says so | no |
| 1062 | MySQL | duplicate entry | no | no | **yes** | no |
| 1205 | MySQL | lock wait timeout | yes | no | no | no (only the statement is undone) |
| 1213 | MySQL | deadlock: InnoDB rolled back the whole transaction | yes | no | no | **yes** |
| 1040 | MySQL | too many connections | yes | no | no | no |
| 1053 | MySQL | server shutdown in progress | yes | no | no | no |
| 3024 | MySQL | statement cancelled by `max_execution_time` | yes | no | no | no |
| 2002, 2003 | MySQL | cannot connect (socket, TCP) | yes | no | no | no |
| 2006, 4031 | MySQL | server gone away, disconnected for inactivity. The number does not prove that the statement was never sent, so libdb runs again only a `SELECT` (once), never a write. A connection that was idle for 10 seconds is probed first, so this is rare | a `SELECT` outside a transaction is run again once by libdb, and fails with this code only if the second try fails too (transient). Every other statement: **no** | **yes** for a write outside a transaction and for `COMMIT`; no for a `SELECT` and for a statement inside a transaction | no | **yes**, in a transaction |
| 2013, or a statement that ran into `read-timeout` (2006 after the read timeout counts as 2013) | MySQL | connection lost **while the server worked** (a lost `COMMIT` too) | **no** when the outcome is unknown (the code is on the transient list, but an unknown outcome is never transient); yes for a lost `SELECT` or a statement inside a transaction | **yes** for a write and for `COMMIT`; a lost `SELECT` or a lost statement inside a transaction is not unknown | no | **yes**, in a transaction |
| `"worker"` | both | the worker thread crashed while running the statement | no | **yes** | no | the transaction is aborted |
| `"worker"` | both | no worker is running, or the connection of the transaction was lost | yes | no | no | |
| `"queue-limit"` | both | more than `queue-limit` queries are waiting | yes | no | no | no |

Everything else is permanent: a syntax error, a missing table, a constraint other than unique, a refused password
(1045). `SqlException` is the only class with a code; `EntityFlushException` carries the `SqlException` as its previous
exception.

### What to do after an outcome-unknown write

Do not run it again blindly: if the first attempt went through, the second one doubles it. Read the state first, then
decide. The way to make that cheap is to design writes that are safe to repeat:

| Kind of write | How to make it safe | After an unknown outcome |
|---------------|---------------------|--------------------------|
| set a value (`coins = 50`, a home position) | an upsert or an `UPDATE ... SET x = ?`: running it twice gives the same row | run it again |
| add to a value (`coins + 50`) | not repeatable. Put it in a transaction with a row that records it (below), or use `#[Version]` | read, compare, decide |
| insert a row that must exist once | a unique key (`#[UniqueIndex]`, `#[Unique]`, a primary key) or `upsert()` / `orIgnore()` | run it again: a duplicate is a unique violation (`isUniqueViolation()`) and means "it did go through" |
| a transfer or purchase | a transaction that also inserts a row with a unique id of the operation (an "idempotency key") | look for that row: present means it committed, absent means it did not |

A lost `COMMIT` on a coin transfer, in full. The function is a real file that the tests run, against a connection whose
`COMMIT` is lost both ways (applied and not applied):

```php
/**
 * Moves coins exactly once. Returns true when the transfer happened and false when it certainly did not: call it
 * again with the same $operation (the idempotency key: make it once, reuse it for every retry).
 *
 * @return Generator<mixed, mixed, mixed, bool>
 * @throws SqlException
 */
public static function transfer(Database $db, string $operation, string $from, string $to, int $amount) : Generator{
    try{
        yield from $db->transaction(function(Transaction $tx) use ($operation, $from, $to, $amount) : Generator{
            // the unique key of "transfers" makes the transfer happen once: a second attempt fails here with a
            // unique violation
            yield from $tx->raw(
                "INSERT INTO transfers (id, source, target, amount) VALUES (?, ?, ?, ?)",
                [$operation, $from, $to, $amount]
            )->run();
            yield from $tx->raw("UPDATE wallets SET coins = coins - ? WHERE owner = ?", [$amount, $from])->run();
            yield from $tx->raw("UPDATE wallets SET coins = coins + ? WHERE owner = ?", [$amount, $to])->run();
        });
        return true;
    }catch(SqlException $e){
        if(!$e->isOutcomeUnknown()){
            throw $e;
        }
        // the COMMIT may have gone through: the row of this operation tells
        $done = yield from $db->raw("SELECT COUNT(*) FROM transfers WHERE id = ?", [$operation])->fetchValue();
        return $done === 1; // true: it happened, do not repeat it. false: it did not, run it again
    }
}
```

Call it as `yield from OutcomeUnknown::transfer($db, $operation, $from, $to, 50)` with an `$operation` made once
(`bin2hex(random_bytes(8))`) and reused by every retry. `true` means the transfer happened. `false` means it did not and
you can call it again with the same `$operation`. A repeat of an operation that did commit fails with a unique violation and
moves nothing.

This is also what `#[Version]` does for entities, and what libdb does for its own batches: an entity `INSERT` of unknown
outcome is dropped and named, never repeated ([When a flush fails](#when-a-flush-fails)).

### Permanent MySQL errors you may meet

These are not transient: libdb does not retry them, and the entity that caused one is dropped or reverted (see
[When a flush fails](#when-a-flush-fails)). The usual meaning:

| Code | Name | Usually means |
|------|------|---------------|
| 1045 | access denied | wrong user or password, or the account may not connect from this host |
| 1049 | unknown database | the `schema` does not exist: create it, libdb does not |
| 1146 | table does not exist | a table was dropped, or you query before `createTable()`/`createMissing()` finished (raw queries do not wait) |
| 1153 | packet too big | a row or batch is larger than `max_allowed_packet`, see [Operating on MySQL](mysql.md) |
| 1406 | data too long | a value is longer than its `VARCHAR(n)` in strict mode |
| 1451, 1452 | foreign key fails | a row still referenced, or a reference to a row that is missing |

## Where a bad config or connection shows up

| Problem | Where | Looks like |
|---------|-------|------------|
| A config section that is invalid (a missing `mysql.schema`, an empty host, a port outside 1 to 65535, a number where YAML must quote a password, the whole config instead of `database:`) | `Database::create()` throws `InvalidArgumentException` | `mysql.schema is required`, `mysql port must be between 1 and 65535`, ... (the message names the key) |
| A key that libdb does not know | `create()` succeeds and logs a warning | `libdb: unknown key "mysql.usernme" in the database config is ignored, check the spelling` |
| A wrong password, an account that may not connect from this host, a schema that does not exist | **the first query**, not `create()`: the worker thread connects when it gets its first job. In a normal plugin that is `createTable()` | `SqlException`; message `Failed to connect to MySQL: Access denied for user 'libdb'@'10.0.0.5' (using password: YES)`, followed by `[SQL: ...]` of the statement that was running. The code is the MySQL one (1045 access denied, 1044 no right on the schema, 1049 unknown schema) and `isTransient()` is false |
| A host that cannot be reached (down, wrong name or port, firewall) | the first query again | `SqlException`, `Failed to connect to MySQL: ` and the reason of the system (`Connection refused`, ...), code 2002 or 2003, `isTransient()` true. A refused connection fails at once, a firewall that drops packets after `connect-timeout` (5 seconds by default) |
| A SQLite file that cannot be opened | the first query | `SqlException`, `Failed to open SQLite database "...": ...` |

The password is not part of any message. A worker that failed to connect does not give up: the next query tries the
connection again, so a server that was down when the plugin started works as soon as it is up, and until then every
query fails with the same error. A failure that nobody awaits (the tick flush of new rows) goes to
[`onError()` and the log](#onerror-and-the-log). The [getting-started page](getting-started.md#where-errors-show-up) shows the
`catch` around `createTable()` that turns the first failure into a log line.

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

**From `flush()`, `save()` and `add()`** you get it thrown. **The tick flush** logs it and gives it to your `onError()`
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
  wait that long: a flush never comes sooner than one second after the failure, however much changes, so a database that is
  down is tried about once a second at most. (The scheduled retry itself may be up to 5 seconds away; a new change
  moves it to one second after the failure.)
- An **internal error** (a `LogicException` of libdb or of the way it was used) is never treated as a rejected write: the
  entities are kept and sent again like after a temporary failure.
- The outcome is **unknown**: an INSERT that may have gone through is dropped and named, never repeated. An UPDATE of
  plain columns is retried. An UPDATE of an entity with `#[Counter]` or `#[Version]` is not, see the next section.

### An unknown outcome for counters and versions

An entity class with a `#[Counter]` or a `#[Version]` property sends `coins = coins + 5` and `... WHERE version = ?`. Those
are not idempotent: running them twice adds 10, or fails on the second version. So when the outcome of such an `UPDATE`
is unknown (the connection was lost while the server worked, a worker crashed, a read timeout), libdb does **not** send it
again. What you see:

- the flush throws `EntityFlushException` (or logs it and gives it to `onError()`, for the flush of a tick). The entity is
  named in `getRevertedEntities()` and `describeReverted()`, and `getPrevious()` is the `SqlException` whose
  `isOutcomeUnknown()` is `true` (a plain rejected UPDATE has `isOutcomeUnknown()` false);
- **in memory the entity is reverted** to the last saved values, so a counter shows the value from before the change.
  **In the database the change may or may not have been applied.** The two can disagree until you read the row;
- the delta is not kept: nothing will be sent again by itself.

To recover, read the row and decide. Do not repeat the change blindly:

```php
try{
    yield from $repo->save($account);
}catch(EntityFlushException $e){
    $unknown = $e->getPrevious() instanceof SqlException && $e->getPrevious()->isOutcomeUnknown();
    if($unknown && in_array($account, $e->getRevertedEntities(), true)){
        yield from $repo->refresh($account);   // memory shows what the database holds now
        // compare $account->coins with what you expected: add the delta again only if it is not there
    }
}
```

For a change that must happen exactly once (a purchase, a transfer), do it in a transaction together with a row that
records it, as in [What to do after an outcome-unknown write](#what-to-do-after-an-outcome-unknown-write). With
`#[Version]`, a write that went through but was reported lost leaves the database one version ahead of the entity: the
next `save()` of the old object throws `StaleEntityException` and reloads it, which is the same signal; `refresh()`
first avoids the extra failure. See also [Versions and counters](entities.md#versions-and-counters).

| Constant | Value |
|----------|-------|
| first retry | 20 ticks (1 s) |
| next retries | 40, then 80 ticks |
| longest wait | 100 ticks (5 s) |
| earliest a flush may follow a failure | 1 s |

Inside a transaction the entity batch is sent after the body returned. If it fails, the transaction is rolled back and the error is thrown from `transaction()`, not into your body (see [Transactions](transactions.md#failures-inside-a-transaction)).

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

`onError()` handlers receive the failures that nobody awaits: the tick flush, a flush that a finder started, a query
started with `$db->async()->then()` that was given no error callback (`then($onSuccess)` only). They run on the server thread, and several can be registered. A
handler that throws is logged and does not disturb anything. The same failures are always logged too, at most once every
30 seconds for the same message (the next line says how often it repeated), so a database that is down does not write a
stack trace every second.

Only a database that was opened with `Database::create()` has such failures. A `createDirect()` database has no flush
of its own.

## Connection failures (MySQL)

- A connection that was idle for more than 10 seconds is probed with `DO 1` before the next statement. If the probe finds
  the connection dead, libdb reconnects silently: nothing of yours was sent. This is outside a transaction only.
- A statement that finds the connection dead anyway (error 2006 or 4031, for example because the server dropped it
  within those 10 seconds) is run again once **only if it is a `SELECT` outside a transaction**. A write fails with
  `isOutcomeUnknown()`, like a connection lost *during* a statement (2013): libdb cannot tell from the number whether it
  was sent, and a silent second run could double a raw `INSERT` or an `UPDATE x = x + 1`. There is no setting to turn
  the probe or the `SELECT` retry off.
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
    }catch(DatabaseException $e){
        $this->logger->error("Not everything was saved: " . $e->getMessage());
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
5. throws a `DatabaseException` if some entities could not be saved: an `EntityFlushException` naming them, or the failure that stopped the last flush. The database is closed anyway.

What `onDisable` does with it: catch `DatabaseException` (`EntityFlushException` is one, and so is the connection failure that
stopped a flush) around `close()`, as the snippet above does, log the message, and carry on: the server is stopping, so there is nothing to retry. `close()` never throws `DatabaseClosedException` itself:
a second `close()` returns at once. The exception is for everything that is *sent* after the close (a command, a quit
handler or a transaction that waited for a connection), so catch it there if such code can run while the server stops.

### How long can shutdown take?

`close()` has no time limit of its own, but every wait inside it is bounded. Worst cases with the default config (the
numbers are derived from `connect-timeout` 5 s, `read-timeout` 60 s and the two flush rounds of `close()`):

| Situation | Bound |
|-----------|-------|
| nothing to save, database healthy | milliseconds |
| SQLite | a lock held by *another process* delays a statement by up to 5 s (the busy timeout); libdb's own connection is the only one in the process |
| MySQL **cannot be reached** (down, firewall drops packets) | one connect attempt per flush round: up to `connect-timeout` (5 s) each, so up to about 10 s for the two rounds. A refused connection fails at once |
| MySQL accepts the connection but **does not answer** | per round, the statement that waits (`BEGIN`, then the `ROLLBACK` of the failed batch on a new connection) is bounded by `read-timeout` (60 s) each, so up to about 120 s per round and **up to about 4 minutes** for the two rounds (a `read-timeout` of 30 s gives about 2 minutes) |
| other queries already queued | each runs before the flush on its connection: add up to `read-timeout` for each one that is stuck |

The second round only runs when the first one put work back because of a temporary failure. To bound it tighter, lower
`read-timeout` (a statement that normally takes longer than that then fails with an unknown outcome, so keep it above
your slowest query) and `connect-timeout`. The unsaved entities of a failed shutdown are named in the
`EntityFlushException` (`getQueuedEntities()` and `describeQueued()` for a log line), so log them: they are what a replay
would need. A crash or `SIGKILL` loses the changes of the last tick or of a pending retry, see
[Entities](entities.md#when-is-sql-sent).

It is safe to call twice. `waitAll()` is the same wait without the closing: it flushes, then blocks until every query has
finished. Use it in tests, not in normal code.

Write something worth keeping before `onDisable` if you can: `yield from $repo->save($entity)` for important changes.

## Lifecycle: disable, enable and reload

- **There is no supported `/reload`.** PocketMine-MP 5 has no reload command (the source of the axolotl-pm 5.51 build has
  none under `command/defaults`), and a plugin cannot be reloaded safely in a running server. To change a plugin, restart.
- **Disable, then enable through a plugin manager** (`disablePlugin()` then `enablePlugin()`, or a plugin that does it) is
  `onDisable()` then `onEnable()` of the same plugin object. Call `close()` in `onDisable()` and `Database::create()` again
  in `onEnable()`: the second call opens a new database with **new worker threads** and new connections. `close()` stops
  and joins the workers of the first one, removes its notifier from the tick sleeper and cancels its tick flush, so nothing
  of the old database keeps running. Keep the new `Database` in the same property, and drop every entity, repository and
  `Transaction` you got from the old one: they belong to a closed database and throw `DatabaseClosedException`.
- **A plugin that uses the database after its own `close()`** gets `DatabaseClosedException` from every query, finder and
  write (`EntityIntegrityTest::testAClosedDatabaseRefusesEntityWork`). Nothing is sent.
- **Nothing static leaks between the two databases.** The static state of libdb is: the entity metadata cache (one entry per
  entity class, built from the class and independent of any database), three `WeakMap`s that tie an entity object to its
  state (an entry disappears with the entity), and two cached closures of `EntityLink`. `AutoloaderLocator` has no state: it
  only reads the registered autoloaders. The old database holds no static reference to be freed.
  `DatabaseLifecycleTest::testAClosedDatabaseCanBeOpenedAgainOnTheSameFile` runs close, create, and a third time, and the
  real-server job does it with worker threads (SQLite and MySQL).
- **Two plugins with different, unshaded libdb versions** cannot be loaded together: PHP has one class `Database`. Shade
  libdb in every plugin you publish ([Publishing your plugin](getting-started.md#publishing-your-plugin-optional)).

## Next

- Every guarantee in one table: [Guarantees at a glance](guarantees.md)
- Seeing what happens: [Observability](observability.md)
- Retrying a transaction: [Transactions](transactions.md#retrying)
- Reference for words: [Glossary](glossary.md)
