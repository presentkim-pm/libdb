# Transactions

**What you will learn:** how to run several statements as one unit, what libdb guarantees about threads, ordering and
isolation, how to do a safe read-modify-write, and when and how to retry.

```php
/** Moves 50 coins from Steve to Alex in one transaction. Returns 50. */
public static function move(Database $db, Users $u) : Generator{
    return yield from $db->transaction(function(Transaction $tx) use ($u) : Generator{
        yield from $tx->update($u)->set($u->coins, $u->coins->minus(50))->where($u->name->eq("Steve"))->execute();
        yield from $tx->update($u)->set($u->coins, $u->coins->plus(50))->where($u->name->eq("Alex"))->execute();
        return 50; // becomes the result of transaction()
    });
}
```

Call it as `$moved = yield from move($db, $users);` (the function is a static method in the test file that this page shows; `$users` is a
[table object](schema.md)).

The transaction commits when the body returns and rolls back when it throws, and the exception reaches your `try` /
`catch`. `$tx` offers the same builders as `$db`: `select`, `insert`, `update`, `delete`, `upsert`, `batchInsert` and `raw`
(and `named(...)->using($tx)`), plus `$tx->entities()` for entities ([Entities](entities.md#entities-in-transactions)).

> [!WARNING]
> Inside the body, run every query on `$tx`, never on `$db`. A transaction holds one connection until it ends. What
> happens when you use `$db` anyway depends on whether a connection is free, so do not rely on either outcome:
>
> - **`$db->transaction()` inside a body always throws a `LogicException`**, whether or not a second connection is free.
>   Transactions do not nest.
> - A query, `$db->flush()`, a finder or `deleteBy()` on the database that would have to **wait** for a connection
>   throws a `LogicException` instead of hanging (with SQLite there is only one connection, so always; with MySQL, when
>   every connection is busy), and the entities that were queued are not lost. `save()`, `remove()` and `refresh()` of an
>   entity that the running transaction holds would wait for the transaction to end: they throw inside its body whatever
>   the number of connections.
> - **A query on `$db` that finds a free MySQL connection is not an error, and that is the dangerous case.** It runs on
>   *another* connection, **outside** the transaction: it does not see the uncommitted changes of the body, is not
>   rolled back with it, and if it needs a row that the body has locked it waits for the body, which waits for it,
>   until the lock wait timeout ends it (error 1205). libdb cannot tell it from a legitimate query of another
>   coroutine, so it does not stop it. Use `$tx`.
>
> Do not keep `$tx` after the body ends, it throws a `LogicException`.

## Guarantees

The guarantees of this page, [Entities](entities.md), [Errors](errors.md) and [Several servers](multi-server.md) in one
table, with the test that proves each: [Guarantees at a glance](guarantees.md).

### Threads

Everything you touch is used from the **server thread only**: `Database`, `Transaction`, repositories and entities. Your
transaction body, your `yield from` continuations, and the callbacks `onError()` and `onSlowQuery()` run on the server
thread. The SQL itself runs on worker threads, but you never see them. So:

- do not pass an entity, a repository or `$tx` to an `AsyncTask` or another thread;
- you need no locks around your own data;
- code between two `yield from` runs without interruption by libdb, but **other** code of the server (other events, other
  coroutines of yours) runs while you wait at a `yield from`. Do not assume that data you read before a `yield from` is
  unchanged after it.

### Ordering

- Queries that you `yield from` one after the other run in that order.
- SQLite has one connection, so everything runs in the order it was sent.
- With several MySQL workers, two queries that you start without waiting for the first may run on different connections
  and finish in either order. If order matters, `yield from` the first before you start the second, or put both in one
  transaction.
- A transaction starts after the queued entity writes of the database are sent and the running ones are done (a finder
  of the transaction would not see them otherwise). It sees everything that was queued before it.
- Inside a transaction, statements run in order on one connection.
- The entity writes that wait for one tick flush go out in one batch. A finder sends what waits before it reads, so it sees your own
  changes ([Entities](entities.md#when-is-sql-sent)).

### Isolation and locks

| | SQLite | MySQL |
|---|--------|-------|
| Start | `BEGIN IMMEDIATE`: takes the write lock at once | `BEGIN`: the server's isolation level, which for InnoDB is `REPEATABLE READ` |
| Other connections | One connection per database, so nothing else in libdb runs meanwhile. A *different process* that writes the same file waits up to 5 seconds, then fails with a transient error | Normal InnoDB locking. Rows you only read are not locked |
| `select()->forUpdate()` | does nothing, the whole database is already locked | `FOR UPDATE`: locks the rows until the end of the transaction |
| Entity finders in a transaction | read the row | read the row with `FOR UPDATE` |

To change the MySQL isolation level for libdb's connections, add a statement to `init-commands`:

```yaml
mysql:
  init-commands:
    - "SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED"
```

### Read-modify-write

"Read a value, compute, write it back" loses updates if someone else writes in between. Pick one:

1. **Do it in one statement.** `update($u)->set($u->coins, $u->coins->plus(50))` is atomic. For entities, use
   `#[Counter]`, which sends `coins = coins + delta` ([Entities](entities.md#versions-and-counters)).
2. **Lock the row** with `forUpdate()` inside a transaction (MySQL; SQLite is already locked):

```php
/** Takes 50 coins from Steve, if he has them: the row is locked until the end of the transaction. */
public static function spend(Database $db, Users $u) : Generator{
    yield from $db->transaction(function(Transaction $tx) use ($u) : Generator{
        $coins = yield from $tx->select($u, $u->coins)->where($u->name->eq("Steve"))->forUpdate()->fetchValue();
        if($coins === null || $coins < 50){
            throw new DomainException("Not enough coins"); // rolls back, and your catch sees it
        }
        yield from $tx->update($u)->set($u->coins, $u->coins->minus(50))->where($u->name->eq("Steve"))->execute();
    });
}
```

3. **Check the version** with `#[Version]` on an entity: a stale write throws `StaleEntityException` and you apply it again.

## Failures inside a transaction

- If the body throws, libdb rolls back and rethrows the same exception.
- The entity changes that you made through `$tx->entities()` are sent **after the body has returned** and before `COMMIT`.
  If that batch fails (`EntityFlushException`, `StaleEntityException`, or the `SqlException` of a statement in it),
  libdb rolls the transaction back and throws the exception **from `transaction()`**, to the code around it. Your body
  has finished by then and cannot catch it, so the `catch` around `yield from $db->transaction(...)` (or your retry loop)
  is the only handler.
- If `COMMIT` itself fails, the exception reaches your `catch` the same way.
- After a MySQL **deadlock** (1213) or a **lost connection**, the server has already rolled back the whole transaction.
  Its later statements fail, `COMMIT` fails, and the `ROLLBACK` that ends it does nothing. Nothing runs on a new
  connection as if it were still in the transaction. Do not catch the error and carry on in the body: let it end the
  transaction and run `transaction()` again. A **lock wait timeout** (1205) only undoes the failing statement
  (MySQL default), so the transaction stays usable.
- The queries of a transaction (`BEGIN`, the body, `COMMIT`, `ROLLBACK`) are not counted against `queue-limit`.
- A worker thread that crashes is noticed within half a second: its running queries fail with
  `isOutcomeUnknown()`, and a transaction that was running on it is aborted.

## How long can a transaction last?

**There is no transaction timeout** and no way to cancel a running transaction from libdb. What bounds its time:

| What is waiting | Limit |
|-----------------|-------|
| one statement on MySQL | `read-timeout` (default 60 s; 0 = no limit). A statement that takes longer fails as a lost connection with an unknown outcome, and the transaction is gone |
| a row lock on MySQL | `innodb_lock_wait_timeout` of the server (default 50 s), then error 1205 for that statement |
| a lock held by another process on SQLite | the busy timeout of 5 s, then a transient error |
| **your own body between two statements** | **nothing.** A body that waits for a player, a timer or another coroutine keeps its connection (and, on SQLite, the write lock of the whole database) until it continues |

So a transaction can last as long as its body wants. While it waits, every other query that needs a connection queues (on
SQLite that is all of them) and `queue-limit` can start to reject new ones. Keep the body to database work: do the
waiting before `transaction()` and the messages after it. To notice a stuck one, watch
[`getStats()`](observability.md): `queuedQueries` that keeps growing while `inFlightQueries` stays at 0 (the workers
have nothing to do but their connection is reserved) is the signature of a body that is waiting for something else,
and `onSlowQuery()` does not see it because no statement is running.

## Retrying

libdb **never re-runs your body**. You decide, from the exception:

| `SqlException` says | Meaning | What to do |
|---------------------|---------|------------|
| `isTransient()` | lock wait timeout (1205), deadlock (1213), a dropped connection before anything ran, a worker that is not running | Running the whole transaction again can succeed. Do it a few times |
| `isOutcomeUnknown()` | the connection broke while the server worked: the statement, or the `COMMIT`, may have been applied | **Do not** re-run blindly. Read the data to find out |
| neither | a constraint violation, a syntax error, ... | Retrying gives the same error. Fix the cause |

```php
/**
 * Runs the transaction again when it failed for a temporary reason (a deadlock, a lock wait timeout, a dropped
 * connection before anything ran). The body runs again from the start, so it must have no side effects outside
 * the database.
 *
 * @template T
 *
 * @param Closure(Transaction) : Generator<mixed, mixed, mixed, T> $body
 *
 * @return Generator<mixed, mixed, mixed, T>
 * @throws SqlException when the failure is not transient, or the attempts are used up
 */
public static function run(Database $db, Closure $body, int $attempts = 3) : Generator{
    for($attempt = 1;; ++$attempt){
        try{
            return yield from $db->transaction($body);
        }catch(SqlException $e){
            // isTransient() is never true when isOutcomeUnknown() is: a COMMIT that may have been applied is
            // not run again here. Read the data and decide, see "What to do after an outcome-unknown write"
            if(!$e->isTransient() || $attempt >= $attempts){
                throw $e;
            }
        }
    }
}
```

Call it as `yield from RetryTransaction::run($db, $body);` (a static method in the test file that this page shows).

> [!IMPORTANT]
> "Lock wait timeout means transient" holds only while the **lock wait ends before `read-timeout`**. MySQL waits
> `innodb_lock_wait_timeout` (default **50 s**) for a row lock and then answers error 1205, which the table above calls
> transient. libdb's `read-timeout` defaults to **60 s**, above that, so a normal lock wait ends as a clean 1205. If you set
> `read-timeout` **below** the lock wait (the old default was 30 s), the client gives up first: the connection is dropped, the
> statement fails as error 2013 with `isOutcomeUnknown()` and the retry advice above becomes "do not re-run". Keep
> `read-timeout` above `innodb_lock_wait_timeout`, see [Operating on MySQL](mysql.md#lock-waits-against-read-timeout).

The loop above catches `SqlException`. A failure of the entity batch before `COMMIT` arrives as an `EntityFlushException`
(or `StaleEntityException`) whose `getPrevious()` is the `SqlException`; catch it too if you want to retry those, and look
at `getPrevious()` the same way.

Because the body may run again, keep it free of side effects outside the database: send the "you paid 50 coins" message
after `transaction()` returned, not inside the body.

An entity batch that fails with a temporary error is retried by libdb itself, see
[Errors](errors.md#when-a-flush-fails). That retry does not apply to the statements of your own transaction body.

## Next

- Where a transaction fits with the cache of entities: [Entities](entities.md#entities-in-transactions)
- Two servers on the same rows: [Several servers](multi-server.md)
- The exception types: [Errors](errors.md)
