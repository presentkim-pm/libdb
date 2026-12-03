# Glossary

**What you will learn:** the words that the libdb docs use, in alphabetical order.

**Aggregate.** A SQL function that turns many rows into one value: `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`.

**await-generator.** The library libdb uses to write asynchronous code as straight-line code. See
[await-generator in 2 minutes](getting-started.md#await-generator-in-2-minutes).

**Batch.** Several statements sent to a worker as one unit. libdb sends all entity changes of a tick as one batch, in one
transaction. A batch is all or nothing.

**Case-sensitive.** `"Alex"` and `"alex"` are different values. libdb text columns are case-sensitive unless you ask for
`#[CaseInsensitive]`. See [Schema](schema.md#text-and-collation).

**Collation.** The rule of a text column for comparing and sorting.

**Counter.** A property marked `#[Counter]`. Its changes are sent as `column = column + delta`, so two servers that add to
it do not overwrite each other.

**DAO (data access object).** A class that hides the SQL behind methods. In libdb the entity and its repository play that
role.

**DDL.** SQL that changes the structure of tables: `CREATE`, `ALTER`, `DROP`. MySQL commits after each one.

**Detached.** An entity that libdb no longer tracks (removed, evicted, from a closed database). You can read it but not
change it. See [Entities](entities.md#lifecycle).

**Dialect.** The flavour of SQL of one database system. libdb supports SQLite and MySQL and compiles the DSL for each.

**DSL (query builder).** `$db->select($table)->where(...)`: queries built from typed objects instead of strings. See
[Queries](queries.md).

**Entity.** A class whose public properties are the columns of a table, and its objects are rows. See [Entities](entities.md).

**Evict.** Tell libdb to forget a saved entity, to free memory. The next finder for that row creates a new object.

**Flush.** Send the waiting entity changes (UPDATEs, INSERTs, DELETEs) to the database. It happens at the end of every
tick, and earlier when you call `save()`, `flush()` or a finder.

**Generator.** A PHP function that contains `yield`. Calling it returns an object that runs later. libdb's asynchronous
calls return generators.

**Identity map.** The rule that loading the same row twice gives the same object.

**Idempotent.** An operation that has the same effect when done twice. An `UPDATE ... SET x = 5` is, an `INSERT` is not.

**In flight.** Sent to a worker and not answered yet.

**Managed / persisted.** Managed: libdb tracks the entity (queued, loaded or inserted). Persisted: its row exists in the
database (not only queued).

**Migration.** A numbered step that changes the database structure once. See [Schema](schema.md#migrations).

**Optimistic lock.** A check "write only if nobody changed the row since I read it". `#[Version]` does it.

**Outcome unknown.** The connection broke while the server worked, so a statement may or may not have been applied. See
[Errors](errors.md#outcome-unknown).

**Phar.** A single-file PHP archive. PocketMine-MP plugins are phars.

**Queued.** A new entity that waits for its INSERT.

**Repository.** `$db->entities(User::class)`: the object that finds, saves and removes the entities of one class.

**Server thread (main thread).** The thread that runs the game loop and your plugin code. libdb never blocks it for a
query, except in `close()` and `waitAll()`.

**Shading.** Renaming the namespace of a library inside your plugin's phar so that two plugins can bundle different
versions of it.

**Tick.** One step of the server's game loop, 50 ms at 20 TPS. "At the end of the tick" is the same tick that PocketMine's
scheduler counts.

**Transaction.** A group of statements that all take effect together or not at all. See [Transactions](transactions.md).

**Transient error.** A failure that may go away if you try again later: a lock timeout, a deadlock, a dropped connection.
`SqlException::isTransient()`.

**Upsert.** Insert a row, or update it if it exists.

**Virion.** A library that is packed into a plugin's phar.

**WAL (write-ahead log).** A SQLite journal mode. Readers and a writer do not block each other as much, and a commit is
cheap. libdb uses it for SQLite files.

**Worker.** A thread that owns one database connection and runs the statements. SQLite has one, MySQL up to
`worker-limit`.
