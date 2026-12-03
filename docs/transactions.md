# Transactions

**What you will learn:** how to run several statements as one unit, what libdb guarantees about threads, ordering and
isolation, how to do a safe read-modify-write, and when and how to retry.

```php
use kim\present\libdb\Transaction;

$moved = yield from $db->transaction(function(Transaction $tx) use ($u) : \Generator{
    yield from $tx->update($u)->set($u->coins, $u->coins->minus(50))->where($u->name->eq("Steve"))->execute();
    yield from $tx->update($u)->set($u->coins, $u->coins->plus(50))->where($u->name->eq("Alex"))->execute();
    return 50; // becomes the result of transaction()
});
```

The transaction commits when the body returns and rolls back when it throws, and the exception reaches your `try` /
`catch`. `$tx` offers the same builders as `$db`: `select`, `insert`, `update`, `delete`, `upsert`, `batchInsert` and `raw`
(and `named(...)->using($tx)`), plus `$tx->entities()` for entities ([Entities](entities.md#entities-in-transactions)).

> [!WARNING]
> Inside the body, run every query on `$tx`, never on `$db`. A transaction holds one connection until it ends, and a
> query sent to `$db` waits for a free one. With SQLite there is only one worker, so the body would wait for itself.
> libdb refuses it with a `LogicException` before it waits: any query, `$db->flush()`, finder or other repository call
> on the database that would have to wait for the transaction (or for a flush that is queued behind it) throws, and the
> entities that were queued are not lost. A nested `$db->transaction()` throws too. With several MySQL workers, a call
> that finds a free connection is not an error, but still not what you want: it is not part of the transaction.
> Do not keep `$tx` after the body ends, it throws a `LogicException`.

## Guarantees

### Threads

Everything you touch is used from the **server thread only**: `Database`, `Transaction`, repositories and entities. Your
transaction body, your `yield from` continuations, and the callbacks `onError()` and `onSlowQuery()` run on the server
thread,. The SQL itself runs on worker threads, but you never see them. So:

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
- The entity writes of one tick go out in one batch. A finder sends what waits before it reads, so it sees your own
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
yield from $db->transaction(function(Transaction $tx) use ($u) : \Generator{
    $coins = yield from $tx->select($u, $u->coins)->where($u->name->eq("Steve"))->forUpdate()->fetchValue();
    if($coins === null || $coins < 50){
        throw new \DomainException("Not enough coins"); // rolls back, and your catch sees it
    }
    yield from $tx->update($u)->set($u->coins, $u->coins->minus(50))->where($u->name->eq("Steve"))->execute();
});
```

3. **Check the version** with `#[Version]` on an entity: a stale write throws `StaleEntityException` and you apply it again.

## Failures inside a transaction

- If the body throws, libdb rolls back and rethrows the same exception.
- An error from the entity batch that is sent before `COMMIT` is thrown to your body, which decides what happens.
- If `COMMIT` itself fails, the exception reaches your `catch`.
- After a MySQL **deadlock** (1213) or a **lost connection**, the server has already rolled back the whole transaction.
  Its later statements fail, `COMMIT` fails, and the `ROLLBACK` that ends it does nothing. Nothing runs on a new
  connection as if it were still in the transaction. Do not catch the error and carry on in the body: let it end the
  transaction and run `transaction()` again. A **lock wait timeout** (1205) only undoes the failing statement
  (MySQL default), so the transaction stays usable.
- The queries of a transaction (`BEGIN`, the body, `COMMIT`, `ROLLBACK`) are not counted against `queue-limit`.
- A worker thread that crashes is noticed within half a second: its running queries fail with
  `isOutcomeUnknown()`, and a transaction that was running on it is aborted.

## Retrying

libdb **never re-runs your body**. You decide, from the exception:

| `SqlException` says | Meaning | What to do |
|---------------------|---------|------------|
| `isTransient()` | lock timeout, deadlock, a dropped connection before anything ran, a worker that is not running | Running the whole transaction again can succeed. Do it a few times |
| `isOutcomeUnknown()` | the connection broke while the server worked: the statement, or the `COMMIT`, may have been applied | **Do not** re-run blindly. Read the data to find out |
| neither | a constraint violation, a syntax error, ... | Retrying gives the same error. Fix the cause |

```php
$attempts = 0;
while(true){
    try{
        yield from $db->transaction($body);
        break;
    }catch(SqlException $e){
        if(!$e->isTransient() || ++$attempts >= 3){
            throw $e;
        }
    }
}
```

Because the body may run again, keep it free of side effects outside the database: send the "you paid 50 coins" message
after `transaction()` returned, not inside the body.

An entity batch that fails with a temporary error is retried by libdb itself, see
[Errors](errors.md#when-a-flush-fails). That retry does not apply to the statements of your own transaction body.

## Next

- Where a transaction fits with the cache of entities: [Entities](entities.md#entities-in-transactions)
- Two servers on the same rows: [Several servers](multi-server.md)
- The exception types: [Errors](errors.md)
