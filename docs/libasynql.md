# Moving from libasynql

**What you will learn:** what carries over unchanged (the config section and your `.sql` files), how each libasynql call
maps to libdb, what behaves differently, and a checklist to move a plugin over one step at a time.

libdb replaces [poggit/libasynql][libasynql-url]. You can keep your SQL and your config, and move to entities or the typed
DSL later, one query at a time.

## What carries over

| libasynql | libdb |
|-----------|-------|
| `config.yml` `database:` section | Works as it is. Pass it to `Database::create($this, $config->get("database"))` ([Configuration](configuration.md)) |
| `libasynql_version` key | Not needed. libdb does not read it, so it does no harm |
| `libasynql::create()` and `DataConnector` | `Database::create()` and `Database` |
| `$connector->close()` | `$db->close()` |
| SQL files and `executeSelect("name", $args)` | The same files with `$db->loadQueries()` and `$db->named("name", $args)->fetchAll()`, see [Query files](queries.md#query-files-libasynql-format), or Table objects and `$db->select(...)` |
| `executeInsert()` (returns the insert id) | `$db->insert(...)->insertId()`, `$db->raw(...)->insertId()` or `$db->named(...)->insertId()` |
| `executeChange()` (returns affected rows) | `$db->update(...)->execute()`, `$db->raw(...)->execute()` or `$db->named(...)->execute()` |
| `executeGeneric()` | `$db->raw(...)->run()`, `$db->named(...)->run()`, `$db->namedBatch(...)` for several statements, or `$db->createMissing(...)` for tables |
| `executeMulti($name, $args, $mode, $handler)` (all results of a multi-statement query) | `$db->namedBatch("name", $args)`: one public `QueryResult` per statement |
| `executeImplRaw($queries, $args, $modes, $handler, $onError)` (SQL strings that are not in a query file) | `$db->raw($sql, $args)`. libasynql has no `executeSelectRaw()` or similar: `executeImplRaw()` is its only raw entry point, and a mapping from the `...Raw` names would map a method that does not exist |
| `loadQueryFile($fh, ?$fileName)` (what `libasynql::create()` does with each file of its `$sqlMap`) | `$db->loadQueries(["sqlite" => $stream, "mysql" => $stream])`: a text or an open stream such as the result of `getResource()` for each dialect. Only the entry of the dialect of this database is read. Call it as often as you have files (like `loadQueryFile()`); a query name that is loaded twice throws `InvalidArgumentException` |
| `loadQuery($statement)` (one `GenericStatement` object added to the connector) | **No equivalent.** libdb has no public statement object: the statements come from `loadQueries()`. For a single statement that is built in code, use `raw()` |
| `setLoggingQueries(true)` / `isLoggingQueries()` (`libasynql::create()` has a `$logQueries` argument that defaults to "not shaded") | `debug-log: true` in the config (or `debugLog: true` in `DatabaseConfig`), default off whether shaded or not. It is fixed when the database opens; there is no runtime switch. What each library logs: [Security](security.md#what-is-logged) |
| `asyncSelect()`, `asyncChange()`, `asyncInsert()`, `asyncGeneric()` (the await-generator twins that libasynql has since 4.x) | The same `yield from` calls on `named()`: `fetchAll()`, `execute()`, `insertId()`, `run()`. `asyncSelectWithInfo()` (rows and column types) has no equivalent: libdb rows are not typed per column |
| `getDialect()` | read `type` of the `DatabaseConfig` you opened the database with. `Database::getDialect()` is `@internal` |
| `waitAll()` | `$db->waitAll()`, which also flushes unsaved entities first. Use it in tests only; `close()` already waits |
| `-- #  :name` placeholders | `:name` placeholders in `raw()` and in query files |
| The `$sqlMap` of `libasynql::create()`: one file (or list of files) per dialect | One file per dialect, passed as `loadQueries(["sqlite" => ..., "mysql" => ...])`; the optional `-- #!sqlite` / `-- #!mysql` header of a file must match the dialect it is loaded for. `raw()` takes a per-dialect array `["sqlite" => ..., "mysql" => ...]` too |
| `list:` variables | A list parameter: `IN :ids` |
| callbacks | await-generator (`yield from`), or `$db->async(...)->then($ok, $err)`, see [Queries](queries.md#without-await-generator) |

> [!NOTE]
> The libasynql column was checked against the source of libasynql (`sof3/libasynql`, the `poggit/libasynql` repository)
> at tag 4.2.3 plus 7 commits, commit `0cb1cb8` of 2026-02-08: `DataConnector`, `DataConnectorImpl`, `libasynql::create()`,
> the thread pool, the SQLite and mysqli threads and the query file parser. Older 4.x versions may differ in details; the
> libdb side of the first four rows and of `close()` is run by the test
> `testTheMigratedHomesWorkWithQueryFilesAndWithEntities`. Nothing is run against libasynql itself.

The quickest way over is to keep your SQL: load your query files with `loadQueries()` (or paste each statement into
`$db->raw()`), then move queries to the DSL or to entities one at a time.

## A worked example: homes, before and after

A plugin with `/sethome` and `/home` on libasynql. The files below are the whole "after", shown as they are, and the tests of the repository analyse and run them, so the
code is known to work (contributors: they are in `tests/docs/migrated`).

**Before** (libasynql, callbacks). The `config.yml` has the `database:` section, and the SQL file is the one below.

```php
use poggit\libasynql\DataConnector;
use poggit\libasynql\libasynql;
use poggit\libasynql\SqlError;

final class Main extends PluginBase{
    private DataConnector $connector;

    protected function onEnable() : void{
        $this->saveDefaultConfig();
        $this->connector = libasynql::create($this, $this->getConfig()->get("database"), [
            "sqlite" => "sqlite.sql",
            "mysql" => "mysql.sql",
        ]);
        $this->connector->executeGeneric("homes.init");
    }

    protected function onDisable() : void{
        $this->connector->waitAll();
        $this->connector->close();
    }

    public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
        $owner = $sender->getUniqueId()->toString();
        $name = $args[0] ?? "home";
        if($command->getName() === "sethome"){
            $position = $sender->getPosition();
            $this->connector->executeChange("homes.set", [
                "owner" => $owner, "name" => $name, "world" => $position->getWorld()->getFolderName(),
                "x" => $position->x, "y" => $position->y, "z" => $position->z,
            ], function(int $changed) use ($sender, $name) : void{
                $sender->sendMessage("Home " . $name . " saved");
            }, function(SqlError $error) use ($sender) : void{
                $sender->sendMessage("Could not save the home");
            });
            return true;
        }
        $this->connector->executeSelect("homes.get", ["owner" => $owner, "name" => $name], function(array $rows) use ($sender, $name) : void{
            if($rows === []){
                $sender->sendMessage("No home called " . $name);
                return;
            }
            $sender->teleport(new Position($rows[0]["x"], $rows[0]["y"], $rows[0]["z"], /* the world of $rows[0]["world"] */));
        });
        return true;
    }
}
```

**After, step 1: keep the SQL.** The query files are the same format. Only the dialect header and the `-- #` lines matter,
so the file did not change; here `resources/sqlite.sql`:

```sql
-- #! sqlite
-- #{ homes
-- #  { init
CREATE TABLE IF NOT EXISTS homes (
    owner TEXT NOT NULL,
    name  TEXT NOT NULL,
    world TEXT NOT NULL,
    x     REAL NOT NULL,
    y     REAL NOT NULL,
    z     REAL NOT NULL,
    PRIMARY KEY (owner, name)
);
-- #  }
-- #  { set
-- #    :owner string
-- #    :name string
-- #    :world string
-- #    :x float
-- #    :y float
-- #    :z float
INSERT OR REPLACE INTO homes (owner, name, world, x, y, z) VALUES (:owner, :name, :world, :x, :y, :z);
-- #  }
-- #  { get
-- #    :owner string
-- #    :name string
SELECT world, x, y, z FROM homes WHERE owner = :owner AND name = :name;
-- #  }
-- #}
```

The MySQL file differs in the same way as before (`ON DUPLICATE KEY UPDATE` instead of `INSERT OR REPLACE`), see
`resources/mysql.sql` in the example. `resources/config.yml` keeps the libasynql `database:` section.

The three operations move into a class that takes the `Database`. Each callback becomes the code after a `yield from`,
and the error callback becomes a `catch`:

```php
<?php

declare(strict_types=1);

namespace migrated;

use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;

/** The homes of the old plugin, kept as SQL files: the libasynql queries now run through `named()`. */
final class NamedHomes{
    public function __construct(private readonly Database $db){
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function init() : Generator{
        yield from $this->db->namedBatch("homes.init");
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function set(string $owner, string $name, string $world, float $x, float $y, float $z) : Generator{
        yield from $this->db->named("homes.set", [
            "owner" => $owner, "name" => $name, "world" => $world, "x" => $x, "y" => $y, "z" => $z
        ])->execute();
    }

    /**
     * @return Generator<mixed, mixed, mixed, array{world: string, x: float, y: float, z: float}|null>
     * @throws DatabaseException
     */
    public function get(string $owner, string $name) : Generator{
        $rows = yield from $this->db->named("homes.get", ["owner" => $owner, "name" => $name])->fetchAll();
        if($rows === []){
            return null;
        }
        // a row is a map of column name to the value as the driver returned it: convert it yourself
        $row = $rows[0];
        return ["world" => (string) $row["world"], "x" => (float) $row["x"], "y" => (float) $row["y"], "z" => (float) $row["z"]];
    }
}
```

The plugin class:

```php
<?php

declare(strict_types=1);

namespace migrated;

use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\world\Position;
use SOFe\AwaitGenerator\Await;

final class Main extends PluginBase{
    private Database $db;
    private NamedHomes $homes;

    protected function onEnable() : void{
        $this->saveDefaultConfig();
        $this->saveResource("sqlite.sql");
        $this->saveResource("mysql.sql");
        try{
            // the "database:" section of the old libasynql config, unchanged
            $this->db = Database::create($this, $this->getConfig()->get("database"));
            $this->db->loadQueries([
                "sqlite" => $this->getResource("sqlite.sql"),
                "mysql" => $this->getResource("mysql.sql"),
            ]);
        }catch(InvalidArgumentException $e){
            $this->getLogger()->error("Bad database setup: " . $e->getMessage());
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        $this->homes = new NamedHomes($this->db);
        Await::f2c(function() : Generator{
            try{
                yield from $this->homes->init();
            }catch(DatabaseException $e){
                $this->getLogger()->error("Cannot create the tables: " . $e->getMessage());
                $this->getServer()->getPluginManager()->disablePlugin($this);
            }
        });
    }

    protected function onDisable() : void{
        if(!isset($this->db)){
            return;
        }
        try{
            $this->db->close(); // the replacement of $connector->waitAll() and $connector->close()
        }catch(DatabaseException $e){
            $this->getLogger()->error("Not everything was saved: " . $e->getMessage());
        }
    }

    public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
        if(!$sender instanceof Player){
            return true;
        }
        $owner = $sender->getUniqueId()->toString();
        $name = $args[0] ?? "home";
        if($command->getName() === "sethome"){
            $position = $sender->getPosition();
            Await::f2c(function() use ($sender, $owner, $name, $position) : Generator{
                try{
                    yield from $this->homes->set(
                        $owner,
                        $name,
                        $position->getWorld()->getFolderName(),
                        $position->x,
                        $position->y,
                        $position->z
                    );
                }catch(DatabaseException $e){ // where the $onError callback was
                    $this->getLogger()->error($e->getMessage());
                    $sender->sendMessage("Could not save the home");
                    return;
                }
                $sender->sendMessage("Home " . $name . " saved");
            });
            return true;
        }
        Await::f2c(function() use ($sender, $owner, $name) : Generator{
            try{
                $home = yield from $this->homes->get($owner, $name);
            }catch(DatabaseException $e){
                $this->getLogger()->error($e->getMessage());
                $sender->sendMessage("Could not read the home");
                return;
            }
            $world = $home === null ? null : $this->getServer()->getWorldManager()->getWorldByName($home["world"]);
            if($home === null || $world === null){
                $sender->sendMessage("No home called " . $name);
                return;
            }
            if($sender->isConnected()){
                $sender->teleport(new Position($home["x"], $home["y"], $home["z"], $world));
            }
        });
        return true;
    }
}
```

Differences that you can see in it: `Database::create()` and `loadQueries()` replace `libasynql::create()` (a bad config or
a malformed query file throws `InvalidArgumentException` at once); `executeChange()` becomes `named(...)->execute()`,
`executeSelect()` becomes `named(...)->fetchAll()`, and `executeGeneric()` of an `init` with several statements becomes
`namedBatch()`; the answer of the select is the same list of rows, `waitAll()` and `close()` become one `close()`.

**After, step 2: entities.** When the query files get in the way, the same three operations written with an entity. There
is no SQL and no row array:

```php
<?php

declare(strict_types=1);

namespace migrated;

use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\UniqueIndex;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

/** The homes as an entity. An entity needs a single id, so the (owner, name) key of the old table becomes a unique index. */
#[TableName("player_homes")]
final class MigratedHome extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(36), UniqueIndex("owner_name")]
    public string $owner;
    #[Varchar(32), UniqueIndex("owner_name")]
    public string $name;
    #[Varchar(64)]
    public string $world = "world";
    public float $x = 0.0;
    public float $y = 0.0;
    public float $z = 0.0;
}
```

```php
<?php

declare(strict_types=1);

namespace migrated;

use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;

/** The same three operations as NamedHomes, written with an entity: no SQL files, no row arrays. */
final class EntityHomes{
    public function __construct(private readonly Database $db){
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function init() : Generator{
        yield from $this->db->entities(MigratedHome::class)->createTable();
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function set(string $owner, string $name, string $world, float $x, float $y, float $z) : Generator{
        $repo = $this->db->entities(MigratedHome::class);
        $home = yield from $repo->findOrCreate(["owner" => $owner, "name" => $name]); // found, or new and queued
        $home->world = $world;
        $home->x = $x;
        $home->y = $y;
        $home->z = $z;
        yield from $repo->save($home); // wait until it is written, like the callback of executeChange()
    }

    /**
     * @return Generator<mixed, mixed, mixed, MigratedHome|null>
     * @throws DatabaseException
     */
    public function get(string $owner, string $name) : Generator{
        return yield from $this->db->entities(MigratedHome::class)->findOneBy(["owner" => $owner, "name" => $name]);
    }
}
```

`NamedHomes` and `EntityHomes` have the same methods, so `Main` changes in one line (`new EntityHomes($this->db)`; its
`get()` returns a `MigratedHome` instead of an array, so `$home["x"]` becomes `$home->x`). Two things to know:

- An entity has **one** `#[Id]`. The old table has the composite key `(owner, name)`, so the entity gets a made-up `id` and
  a unique index over the two columns, and it lives in a **new table** (`player_homes`). Copy the old rows once, for
  example in a `$db->migrate()` step: `INSERT INTO player_homes (owner, name, world, x, y, z) SELECT owner, name, world, x, y, z FROM homes`.
  libdb will not use a table that does not have the columns of the class ([Schema](schema.md)).
- `set()` ends with `save()`, which is what makes it behave like the callback of `executeChange()`: it returns after the row is
  written. Without it, the write goes out with the tick flush (the start of the next tick).

## Moving a live server: rollback and big tables

**What libdb changes in your database.** Nothing that libasynql cannot live with: libdb never alters an existing table.
It creates the tables of your entities (new ones, if you use new names), `libdb_migrations` if you call `migrate()`, and
it switches a SQLite file to WAL mode, which stays in the file (next to it you will see `-wal` and `-shm` files while it
is open; any SQLite client reads it). The old libasynql tables, their rows and their collation are as they were.

**A rollback path.** Plan the move in two releases, so that you can go back at any time:

1. **Release A (the move).** libdb reads and writes the **new** tables, and the old tables stay where they are. Do not drop
   them, do not rename them. Take a backup of the database file or a dump before the first start.
2. **Going back** means installing the previous plugin version, which uses the old tables again. What libdb wrote after the
   move is only in the new tables, so copy it back first with the statement of the next recipe with the two table names
   swapped (and an `UPDATE` for the rows that exist in both), or accept losing it.
3. **Release B**, one or two releases later, when nobody wants to go back: remove the old tables with a `migrate()` step
   (`DROP TABLE`) and stop reading them.

While releases A and B overlap you can also keep a **dual-read window**: when the new table has no row for a key, look in
the old table and copy that row over. For data that is read once per player (a join) that is one extra query per player
who has not been moved yet.

**Big tables: copy in chunks.** A single `INSERT ... SELECT` of millions of rows holds a lock (the write lock of the
whole SQLite file) and blocks everything else for as long as it takes, and a `migrate()` step is one transaction, so a
step that copies everything is the same single big statement. Use `migrate()` for the quick DDL steps and the final
`DROP TABLE`; create the new table with `createTable()`, then copy in chunks that commit one by one, and repeat until a
chunk copies nothing. The statement skips rows that are already there, so it can be stopped and started again at any point, and it
also catches up the rows that an older plugin version wrote in the meantime. It is plain SQL that both databases accept:

```php
yield from $db->entities(MigratedHome::class)->createTable();   // the new table, `player_homes`

do{
    $copied = yield from $db->raw(
        "INSERT INTO player_homes (owner, name, world, x, y, z) "
        . "SELECT h.owner, h.name, h.world, h.x, h.y, h.z FROM homes h "
        . "WHERE NOT EXISTS (SELECT 1 FROM player_homes p WHERE p.owner = h.owner AND p.name = h.name) "
        . "ORDER BY h.owner, h.name LIMIT 5000"
    )->execute();   // the number of rows that this chunk inserted
}while($copied > 0);
```

Each chunk is its own statement and commits by itself, so other queries run between the chunks (on SQLite they wait only for
one chunk). The unique index of `(owner, name)` on the new table is what makes the `NOT EXISTS` check fast. Start the
loop in the background (do not wait for it in `onEnable`) when the table is large, and tell your players what is
moved so far. Check the result before release B with `SELECT COUNT(*)` on both tables.

## How behaviour differs

| | libasynql | libdb |
|---|-----------|-------|
| Result delivery | callbacks (`executeX`), or await-generator generators (`asyncX`) | generators (`yield from`), or `$db->async(...)->then(...)` |
| Errors | an optional `$onError` callback with `SqlError`; with no callback the message is logged at error level | an exception at the `yield from` (`DatabaseException`); failures nobody awaits go to `onError()` and the log |
| Closing | `waitAll()`, then `close()` | `close()` flushes entities, waits and closes. It **blocks** the server thread and throws a `DatabaseException` (an `EntityFlushException` when entities could not be saved) ([Errors](errors.md#shutdown)). `waitAll()` exists too, for tests |
| Transactions | no transaction API and no `BEGIN` anywhere in the library: every statement commits by itself, and the statements of a `-- #&` query are sent one after the other without a transaction | `$db->transaction()`: one connection, commit or rollback for you, [Transactions](transactions.md). `namedBatch()` runs the statements of a `-- #&` query in one transaction (on MySQL DDL statements cannot be rolled back) |
| Statement parameters | `:name` of the query file | `:name` or `?` in `raw()`, `:name` in query files; mixing both in one statement throws `InvalidArgumentException` |
| Rows | `list<array<string, mixed>>` as the driver returned them | the same for raw and named queries; typed `ResultRow` for the DSL; objects for entities |
| Inserted id | the callback gets the insert id and the affected rows | `insertId()` and `execute()` are separate calls. libdb never generates `INSERT ... RETURNING`; write it yourself in `raw()` if your server version has it |
| Default `worker-limit` | **1**, for SQLite and for MySQL (`$configData["worker-limit"] ?? 1`) | **2** for MySQL; SQLite always one connection and the key is ignored ([Configuration](configuration.md#sizing-worker-limit)) |
| Pool and ordering | workers are started lazily, up to `worker-limit`: a new one only when a query is added while every existing worker is busy. At the default of 1 every query runs in the order it was sent. With more, queries run in parallel and finish in any order | MySQL: `worker-limit` (1 to 16) connections, 2 by default: queries you start together may run in any order. SQLite: one connection, order sent. **A libasynql plugin that relied on the order of its queries needs `worker-limit: 1`** |
| SQLite connections | up to `worker-limit` connections to the same file, one per worker | one connection, whatever `worker-limit` says |
| SQLite lock | each connection sets a busy timeout of 60 s; no `BEGIN` | libdb transactions and batches use `BEGIN IMMEDIATE`: they take the write lock at once, and wait up to 5 s for it (busy timeout 5000 ms) |
| MySQL transactions | none | `BEGIN` (the isolation level of the server), pinned to one connection |
| MySQL connection loss | a worker pings before each query and, when the ping fails, reconnects with a pause of 1, 2, 4, ... seconds until it works (it blocks that worker) | classified errors (`isTransient()`, `isOutcomeUnknown()`), a bounded policy ([Errors](errors.md)) |
| Bound values | MySQL: strings are bound, numbers are written into the SQL text. SQLite: strings are escaped and written into the SQL text (`SQLite3::escapeString`) | always bound parameters ([Security](security.md)) |
| Logging | `debug` message with the SQL and the arguments of every query, on by default when the library is not shaded | off by default, see [Security](security.md#what-is-logged) |
| Collation of new text columns | whatever your `CREATE TABLE` says (on MySQL the server default, which is case-insensitive) | tables that libdb creates are case-sensitive (`utf8mb4_bin`) |
| Cache | none | entities: loaded rows are kept while you reference them and are the same object every time |

## libdb compared with libasynql

A factual comparison, not a benchmark. **There is no benchmark of libdb against libasynql**: a fair one needs both
libraries on the same server job, schema and pool size, and CI has none (see
[Known limitations](guarantees.md#known-limitations)). The libdb column is checked against the source and the tests. The
libasynql column is checked against the libasynql source (tag 4.2.3 plus 7 commits, commit `0cb1cb8`, 2026-02-08).

| Topic | libasynql | libdb |
|-------|-----------|-------|
| Threads | worker threads (`pmmp\thread`), SQLite and MySQL alike: up to `worker-limit` of them, started when a query finds every worker busy; default 1 | worker threads (`pmmpthread`): SQLite one connection, MySQL `worker-limit` 1 to 16, default 2 ([Configuration](configuration.md)) |
| Query files | `-- #{` groups, `:variables`, `-- #&` statements | the same format, read by `loadQueries()`; `named()` and `namedBatch()` |
| DSL / builders | none: you write SQL | typed table objects and a query DSL, and raw SQL |
| Entities | none | entity classes with tracked changes, identity map, `#[Version]`, `#[Counter]` ([Entities](entities.md)) |
| Transactions | none: no `BEGIN`, `COMMIT` or `ROLLBACK` in the library; you can only write them as statements, which are not tied to one connection once `worker-limit` is above 1 | `$db->transaction()` on one connection, rollback on exception ([Transactions](transactions.md)) |
| Retries and outcome unknown | the error goes to your callback as `SqlError` (stage, message, query, arguments); no classification and no retry. A MySQL worker reconnects forever when its ping fails | `isTransient()`, `isOutcomeUnknown()`, `isUniqueViolation()`; entity flushes retry with a back-off, a transaction body is never re-run ([Errors](errors.md)) |
| Batching | one statement per call; several statements of an init query | `namedBatch()`, `batchInsert()` and the tick flush: one batch and one transaction per flush |
| Style | callbacks, and `asyncX()` generators for await-generator | await-generator generators, or `async()->then()` |
| Several servers | not addressed by the library | `#[Version]`, `#[Counter]`, `fresh: true`, a guide ([Several servers](multi-server.md)); a CI test with two real server processes for the `#[Version]`, `#[Counter]`, `migrate()` and unique-key claims ([what it proves](multi-server.md#what-the-tests-prove-and-what-they-do-not)) |
| Observability | query logging (`setLoggingQueries`); `SqlThreadPool::getLoad()` is internal | `getStats()`, `onSlowQuery()`, `onError()`, `debug-log` ([Observability](observability.md)) |
| Packaging | a virion on Poggit (`sof3/libasynql` on Packagist) | a Composer package packed (and shaded) into your phar; no Poggit ([Getting started](getting-started.md)) |
| Platform | PocketMine-MP 5 (`pocketmine/pocketmine-mp ^5.0.0-BETA4`) | developed and tested on axolotl-pm 5.51+, PHP 8.4+; Composer allows any PocketMine-MP 5, stock PocketMine is not tested ([Compatibility](compatibility.md)) |

What costs more or less, qualitatively: libdb adds a thread hand-over per awaited query that callbacks have too, an
identity map (memory only while you hold the objects), and a flush task per tick when entities change. It saves round trips
by batching entity writes. Whether that is faster for your plugin is a measurement you have to make.

## What does not carry over

- **Query file features that libdb does not read.** `-- #*` documentation lines, the `timestamp` variable type, the
  `list?` type (a list that may be empty) and defaults of lists. libdb rejects each at `loadQueries()` with the message
  `unknown directive` or `cannot read the variable` and the line number, so a file that relies on one of them fails at
  start, not at the first call. Delete the `-- #*` lines (move them to `--` comments), write `list:int` (an empty list in libdb
  becomes `IN (NULL)`, which matches nothing: [Queries](queries.md#raw-sql)), and pass a `timestamp` as an `int` and convert it in the SQL (`FROM_UNIXTIME(:t)` on MySQL).
- **Dialect choice inside a query.** libdb picks the dialect per file and parses no per-dialect variants inside a query.
  The `-- #!` header is optional in libdb (libasynql requires it as the first line); when it is there it must name the
  dialect the file is loaded for.
- **Files with both dialects.** libasynql does not have them either: its parser accepts one `-- #!` line per file
  ("Dialect declared more than once"), and `libasynql::create()` takes a file list for each dialect. The files you pass in
  `$sqlMap` map one to one to `loadQueries(["sqlite" => ..., "mysql" => ...])`.
- **`close()` and `waitAll()` during `onDisable()`.** libasynql's `waitAll()` only waits for its queries, and you call
  `close()` afterwards. libdb's `close()` does both and also flushes unsaved entities first, so a plugin that moves over
  can drop the separate `waitAll()` call. It blocks the server thread in both libraries.
- **Callbacks.** libdb answers are generators. Your code becomes a generator started with `Await::f2c()`
  ([await-generator in 2 minutes](getting-started.md#await-generator-in-2-minutes)). Errors are exceptions
  (`DatabaseException`), thrown at the `yield from`, not a separate error callback.
- **Order of callbacks.** Do not rely on two queries finishing in the order you started them unless you `yield from` the
  first before you start the second ([ordering](transactions.md#ordering)). With one SQLite connection the order is the
  order sent, with a MySQL pool it is not guaranteed. **This is the pool default trap:** libasynql starts with
  `worker-limit` 1 (strict order) and libdb with 2 on MySQL, see the checklist.
- **Thread of the answer.** Answers continue on the server thread, like libasynql callbacks. Do not use libdb objects in
  other threads.
- **Row shape.** `fetchAll()` of a raw or named query returns `list<array<string, int|float|string|null>>`: column name to
  value, as the driver returned it. A MySQL `DECIMAL` or a very large integer can be a string. The typed DSL
  (`ResultRow::get()`) and entities convert for you.
- **Values in the SQL text.** libasynql writes numbers, and on SQLite also strings, into the SQL text. libdb always binds
  values. The results are the same for correct input; a test that compares the logged SQL text with the old one needs
  updating.
- **Collation.** libdb creates MySQL text columns case-sensitively (`utf8mb4_bin`). A table that libasynql created keeps the
  server default (case-insensitive). libdb does not change existing tables. See [Schema](schema.md#text-and-collation).
- **SQLite journal.** libdb opens SQLite files in WAL mode. The mode is stored in the file, so it stays after libdb
  has opened it once.

## Checklist

1. Add libdb and `sof3/await-generator` to your plugin (`composer require presentkim/libdb`, see the
   [README](../README.md#install)) and shade them into your phar.
2. Keep the `database:` section of your config. Remove `libasynql_version` when you like.
3. Replace `libasynql::create()` with `Database::create()`, and `close()` with a `try` / `catch` around `$db->close()`
   ([Getting started](getting-started.md#3-mainphp-the-whole-file)).
4. Load your query files with `$db->loadQueries(["sqlite" => ..., "mysql" => ...])` and replace each
   `$connector->executeX("name", $args, $onSuccess, $onError)` with `yield from $db->named("name", $args)->fetchAll()` (or
   `execute()`, `insertId()`, `run()`). The query names stay the same.
5. Move the callback bodies into the generator, after the `yield from`. Put a `try` / `catch (DatabaseException $e)` where
   the `$onError` callback was.
6. **Set `worker-limit: 1` under `database:` if your plugin relies on the order of its queries.** libasynql's default is 1
   (one connection, FIFO) for SQLite and for MySQL. libdb's default for MySQL is 2, so two queries that you start without
   waiting for the first can finish in the other order, or the second can even run first
   ([Ordering](transactions.md#ordering)). Plugins that write and then read in separate callbacks, or that insert a row
   and then a row that refers to it, are the usual victims. The better fix is to `yield from` the first query before you
   start the second, or to use a transaction; `worker-limit: 1` is the one-line fix to keep the old behaviour while you move over.
   On SQLite nothing changes: libdb uses one connection and the order sent.
7. Test with your existing database: nothing in it has to change.
8. Remove the libasynql virion from your plugin once nothing calls it.
9. Over time, move hot or repetitive queries to entities ([Entities](entities.md)), where a property assignment replaces
   an `UPDATE`.

Both libraries can be used in one plugin while you move over, each with its own connections. On a SQLite file that
means two writers: libdb waits up to 5 s for a lock that libasynql holds, and takes the write lock at the start of each
of its transactions (`BEGIN IMMEDIATE`), so keep writes to one library at a time to avoid lock waits.

## Next

- Everything about query files: [Queries](queries.md#query-files-libasynql-format)
- Entities, the main way to use libdb: [Entities](entities.md)

[libasynql-url]: https://github.com/poggit/libasynql
