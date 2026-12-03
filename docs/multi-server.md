# Several servers on one database

**What you will learn:** what goes wrong when two servers (or a web panel, or a tool) write the same rows of one MySQL
database, and which libdb features keep your data correct: `#[Version]`, `#[Counter]`, unique indexes, `refresh()` and
`invalidate()`.

libdb is built for one server per database. It also works with several, if you know the points below. (A SQLite file
belongs to one server. Several servers need MySQL.)

## Loaded entities are a cache of this process

When a row is loaded, libdb keeps the object in memory and returns it again for every later finder (the *identity map*,
see [Entities](entities.md#rules-of-an-entity)). That is the reason it is fast, and the reason it can be **stale**: if
another server changes the row, your object does not notice. A finder never overwrites a loaded object either.

The tools, from cheap to strict:

| Tool | What it does |
|------|--------------|
| `$repo->refresh($entity)` | reloads the row now and drops your unsent changes |
| `findById($id, fresh: true)` | reads the row now, keeps your unsent changes (only columns without one are replaced) |
| `$repo->invalidate($entity)` / `invalidateAll()` | marks it stale: the next finder that meets the entity reads the row again and merges it, keeping unsent changes |
| `#[Version]` | turns a lost update into an error you can handle |
| `#[Counter]` | makes increments add up |
| a unique index | makes the database the judge of "who was first" |

`invalidate()` only takes effect when a finder meets the entity. An entity that you hold in your own map and read
through its properties is never reread by itself: call `refresh()` for it when you know that it changed (a message from
the other server, a command, a timer).

```php
// every 30 seconds, make the next lookup of any loaded Wallet read the row again
$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
    $this->db->entities(Wallet::class)->invalidateAll();
}), 20 * 30);
```

## Two servers change the same row

An `UPDATE` sets **only the columns you changed**. If server A changes `coins` and server B changes `nick`, both
changes survive. If both change `coins`, the later UPDATE wins and the earlier one is lost, unless you use one of these:

- **`#[Counter]`** sends `coins = coins + delta` instead of the new value. Server A adds 5 and server B adds 5: the
  row goes up by 10, whatever each one had cached. Use it for balances and statistics that only grow or shrink by
  amounts. A rejected UPDATE loses its delta.
- **`#[Version]`** is an optimistic lock: the UPDATE says `WHERE id = ? AND version = ?`. If another server changed the
  row first, no row matches, libdb reloads the entity, drops your change, and throws `StaleEntityException` from the
  flush. Read the entity again and apply your change again.

```php
#[TableName("wallets")]
final class Wallet extends Entity{
    #[Id] public string $owner;
    #[Version] public int $version = 0;
    #[Counter] public int $coins = 0;
}
```

For a read-modify-write that must be exact (a trade, a purchase), use a [transaction with `forUpdate()`](transactions.md#read-modify-write).

## `findOrCreate` is not atomic

`findOrCreate()` is "find, and if there is no row, queue an insert". Between the two steps another server (or, with two
overlapping calls, the same one) can insert the row. The **unique constraint is the only real arbiter**: the second INSERT
fails with a unique violation. So:

1. Make sure a unique index covers the criteria. An `#[Id]` already does. For a pair like `(owner, name)` use
   `#[UniqueIndex("group")]` on both properties.
2. Do not wait for the end-of-tick flush to find out. `yield from $repo->save($entity)` and handle the violation:

```php
$data = yield from $repo->findOrCreate(["uuid" => $uuid]);
try{
    yield from $repo->save($data);                          // the INSERT is sent now
}catch(EntityFlushException $e){
    if(!$e->isUniqueViolation()){
        throw $e;
    }
    // another server inserted the row first. $data was dropped (it is a plain object again): read the real row
    $data = yield from $repo->findOneBy(["uuid" => $uuid]);
    if($data === null){
        throw $e; // a different unique column clashed
    }
}
```

If you skip step 2, a violation in the end-of-tick flush is only logged and given to `onError()`, and the entity you
hold is a plain object that is no longer stored. Its changes go nowhere.

## Schema changes and `migrate()`

- Each step of `migrate()` runs in a transaction, and the step is recorded in `libdb_migrations` as its last statement.
  If two servers start at the same moment and both see a step as not applied, both run it. The slower one fails when it
  records the step (a unique violation) and rolls back. On SQLite that undoes the step. **On MySQL a DDL statement
  (`ALTER TABLE`...) cannot be rolled back**, so the step may have run twice and its second run fails halfway.
- So: let one server run the migrations first (start it before the others), or make each step safe to repeat
  (`ADD COLUMN` only when the column is missing). More in [Schema](schema.md#migrations).
- `createTable()` uses `CREATE TABLE IF NOT EXISTS`, so starting two servers together is harmless.

## Next

- Optimistic locks and exceptions: [Errors](errors.md)
- Locking rows: [Transactions](transactions.md)
- Adding a column to a live table: [Schema](schema.md)
