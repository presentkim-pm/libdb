# Glossary

**What you will learn:** what the words of the libdb docs mean, in plain language. You do not need to read this page from
top to bottom: the docs link a word here the first time they use it.

**In your first plugin you meet these:** [tick](#tick), [flush](#flush), [entity](#entity), [repository](#repository),
[generator](#generator), [await-generator](#await-generator), [Composer](#composer), [phar](#phar), [virion](#virion),
[shading](#shading), [identity map](#identity-map), [weak reference](#weak-reference), [evict](#evict) and
[worker](#worker). The rest are for later.

### Aggregate
A SQL function that turns many rows into one value: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`.

### await-generator
The library libdb uses to write code that waits for the database as if it were ordinary top-to-bottom code. You write
`yield from` where the answer is needed. See [await-generator in 2 minutes](getting-started.md#await-generator-in-2-minutes).

### Batch
Several statements that are sent to a worker as one unit. libdb sends all entity changes that wait for the [tick flush](#tick-flush) as one batch, in one
[transaction](#transaction): all of them are written, or none.

### Case-sensitive
`"Alex"` and `"alex"` are different values. libdb text columns are case-sensitive unless you ask for
`#[CaseInsensitive]`. See [Schema](schema.md#text-and-collation).

### Collation
The rule of a text column for comparing and sorting (for example whether `a` and `A` are equal).

### Composer
The package manager of PHP. `composer require presentkim/libdb` downloads libdb into the `vendor/` folder of your plugin.
You run it on your own computer, not on the server. Download it from [getcomposer.org](https://getcomposer.org/).

### Counter
A property marked `#[Counter]`. Its changes are sent as `column = column + delta`, so two servers that add to it do not
overwrite each other.

### DAO (data access object)
A class that hides the SQL behind methods. In libdb the entity and its repository play that role.

### DDL
SQL that changes the structure of tables: `CREATE`, `ALTER`, `DROP`. MySQL commits after each one.

### Detached
An entity that libdb no longer tracks (removed, evicted, or from a closed database). You can still read it but not change
it. See [Entities](entities.md#lifecycle).

### Dialect
The flavour of SQL of one database system. libdb supports SQLite and MySQL and writes the right SQL for each.

### DSL (query builder)
`$db->select($table)->where(...)`: queries that you build from typed objects instead of writing SQL strings. See
[Queries](queries.md).

### Entity
A class whose public properties are the columns of a table. Its objects are the rows. For example `PlayerData` with
`$uuid` and `$coins` is a table `player_data`. See [Entities](entities.md).

### Evict
Tell libdb to forget a saved entity so that its memory is freed. The next finder for that row creates a new object.
Optional: libdb frees an object that nobody uses by itself (see [weak reference](#weak-reference)).

### Flush
Send the changes that are waiting (UPDATE, INSERT and DELETE statements) to the database. libdb flushes with the [tick flush](#tick-flush) (the start of the next tick), and earlier when you call `save()`, `flush()` or a finder. "Changing a property sends nothing yet: the flush
sends it."

### Generator
A PHP function that contains `yield`. Calling it does not run it, it gives you an object that is run later. The
asynchronous calls of libdb return generators, which is why you write `yield from` in front of them.

### Identity map
The rule that loading the same row twice gives you the same object, not two copies. It is what lets `$data->coins += 1`
on one object be the change that libdb sends.

### Idempotent
An operation that has the same effect when it is done twice. An `UPDATE ... SET x = 5` is, an `INSERT` is not.

### In flight
Sent to a worker and not answered yet.

### Managed
libdb tracks the entity: it is queued, loaded or inserted, and not removed, evicted or from a closed database.

### Migration
A numbered step that changes the structure of the database once. See [Schema](schema.md#migrations).

### Optimistic lock
A check "write only if nobody changed the row since I read it". `#[Version]` does it.

### Outcome unknown
The connection broke while the server worked, so a statement may or may not have been applied. See
[Errors](errors.md#outcome-unknown).

### Persisted
The row of the entity exists in the database (not only queued).

### Phar
A single-file PHP archive. PocketMine-MP plugins are `.phar` files that you put into the `plugins/` folder.

### pmmpthread
The PHP extension that gives PocketMine-MP its threads. The PHP binary of the server already includes it.

### Queued
A new entity that waits for its INSERT.

### Repository
`$db->entities(User::class)`: the object that finds, saves and removes the entities of one class.

### Server thread (main thread)
The thread that runs the game loop and your plugin code. libdb never makes it wait for a query, except in `close()` and
`waitAll()`.

### Shading
Renaming the namespace of a library inside your plugin's phar (for example `kim\present\libdb` becomes
`yourplugin\libs\kim\present\libdb`), so that two plugins that bundle different versions of it do not clash. You need it
only to publish a plugin, see [Publishing your plugin](getting-started.md#publishing-your-plugin-optional).

### Tick
One step of the server's game loop: 50 ms, so 20 per second. PocketMine runs all the work of a step (the plugin
scheduler first, then the worlds and the network: events, commands, movement) and then starts the next one.

### Tick flush
The moment where libdb sends the entity changes that wait, and the only name these docs use for it. When an entity
changes (or is persisted), libdb schedules a task of your plugin with a delay of 0 ticks. PocketMine runs such a task in
the scheduler pass at the **start of the next server tick**, before the worlds and the network of that tick, so
**everything changed before that task runs shares one batch**: one trip to the worker thread and one transaction. It is
not the end of the tick in which you changed something, and it is not "the same tick": the change is sent within one tick
(about 50 ms at 20 TPS on an idle server, later on a tick that runs long), and `save()`, `flush()`, a finder or a
transaction send it earlier. After a failure with a temporary cause the tick flush is delayed, see
[Errors](errors.md#when-a-flush-fails). It exists with `Database::create()`; a database from `createDirect()` has none.

### Transaction
A group of statements that all take effect together or not at all. See [Transactions](transactions.md).

### Transient error
A failure that may go away if you try again later: a lock timeout, a deadlock, a dropped connection.
`SqlException::isTransient()`.

### Upsert
Insert a row, or update it if it exists.

### Virion
A library that is packed into the phar of a plugin, so that the plugin brings it along. libdb is one: your plugin's phar
contains libdb. Getting started shows [how to pack it](getting-started.md#5-build-it-and-run-it).

### WAL (write-ahead log)
A SQLite journal mode. Readers and a writer block each other less, and a commit is cheap. libdb uses it for SQLite files.

### Weak reference
A reference that does not keep an object alive. libdb remembers the loaded entities only weakly: when your code no longer
holds one, PHP frees it. That is why you do not have to free entities by hand.

### Worker
A thread that owns one database connection and runs the statements, so that the server thread does not have to wait.
SQLite has one worker, MySQL up to `worker-limit`. The workers need no code from you.
