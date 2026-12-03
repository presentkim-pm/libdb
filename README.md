<!-- PROJECT BADGES -->
<div align="center">

[![Packagist][packagist-badge]][packagist-url]
[![CI][ci-badge]][ci-url]
[![Stars][stars-badge]][stars-url]
[![License][license-badge]][license-url]

</div>


<!-- PROJECT LOGO -->
<br />
<div align="center">
  <img src="https://raw.githubusercontent.com/presentkim-pm/libdb/main/assets/icon.png" alt="Logo" width="80" height="80"/>
  <h3>libdb</h3>
  <p align="center">
    Async SQL for axolotl-pm/PocketMine-MP: write the DAO class and libdb does the rest, with a typed query DSL and raw SQL for special cases, on SQLite and MySQL

[Packagist][packagist-url] · [Changelog](CHANGELOG.md) · [Report a bug][issues-url] · [Request a feature][issues-url]

  </p>
</div>

```php
#[Table("users")]
final class User extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(32), Unique]
    public string $name;
    public int $coins = 0;
}

$repo = $db->entities(User::class);
$user = yield from $repo->findById(1);
$user->coins += 10; // that is all: libdb sends the UPDATE for you, batched with every other change of the tick

$new = new User();
$new->name = "Steve";
$repo->persist($new); // INSERTs of the same tick share one multi-row statement
```

-----

## 🌟 Why libdb?

An async SQL library for plugins that replaces [poggit/libasynql][libasynql-url]. Queries run on worker threads and
come back as [await-generator][await-generator-url] generators.

- **Write the DAO class, nothing else** : declare a class with typed public properties and a few attributes. libdb
  derives the table, creates it, loads rows as objects and tracks your changes. `$user->coins += 10;` is all it takes
- **Fast by default** : every change and new row of a tick is sent in one batch, as one worker round trip and one
  transaction. Loaded rows are kept in memory, so `findById()` of a loaded entity costs no query
- **Typed tables and query DSL** : when you need joins, aggregates or upserts, declare a `Table` class and every
  column is a typed object. `$row->get($users->coins)` is an `int` for PHPStan and at runtime. Plain SQL with `?` and
  `:name` parameters is there when you want full control
- **SQLite and MySQL** : the same code runs on both. The DSL compiles per dialect, and raw SQL can be given per dialect
- **Worker threads** : SQLite uses one worker, MySQL a configurable pool. The server thread is never blocked
- **Transactions and migrations** : `$db->transaction()` commits or rolls back for you, `$db->migrate()` applies
  versioned steps once
- **await-generator API** : `yield from` a query, use `try` / `catch` for `SqlException`. Callbacks work too
- **libasynql-like config** : the `type` / `sqlite` / `mysql` / `worker-limit` section is read as it is

-----

## 📦 Installation

```sh
composer require presentkim/libdb
```

This also installs [`sof3/await-generator`](https://packagist.org/packages/sof3/await-generator).

| Requirement | Version                                                           |
|-------------|-------------------------------------------------------------------|
| Server      | [axolotl-pm/PocketMine-MP][axolotl-url] or stock PocketMine-MP 5 (libdb only uses pmmpthread and snooze, which both provide) |
| PHP         | **8.4** or newer, with `sqlite3` and/or `mysqli` for the database you use |

> Using it in a plugin: plugins built from [presentkim-pm/plugin-template][plugin-template-url] bundle Composer
> libraries into the phar with shaded namespaces at release, so `composer require` is all a plugin needs.
>
> Without that template, bundle libdb yourself: install it with Composer, pack `vendor/` into your phar, and shade
> `kim\present\libdb` and `SOFe\AwaitGenerator` into a namespace of your own (for example with
> [humbug/php-scoper](https://github.com/humbug/php-scoper)), so that two plugins that bundle different versions do
> not clash. Do not shade `pocketmine\*`, `pmmp\thread\*` or the PHP extensions: libdb uses them from the server.
> Entities are plain classes of your plugin, so they are shaded with it.

-----

## 🚀 Usage

All classes are in `kim\present\libdb` unless noted.

### Config

`Database::create()` takes the config section of your plugin. The format follows libasynql, so an existing section keeps
working.

```yaml
database:
  # "sqlite" or "mysql"
  type: sqlite

  sqlite:
    # relative paths are resolved against the plugin data folder
    file: data.sqlite

  mysql:
    host: 127.0.0.1
    port: 3306
    username: root
    password: ""
    schema: myplugin

  # MySQL only: how many connections (worker threads) to open. SQLite always uses one
  worker-limit: 2
```

Only the section of the chosen `type` is read. `sqlite.file` defaults to `data.sqlite`, `mysql.schema` is required, and
other keys are ignored. A wrong type, a missing key or a missing `database:` section throws an `InvalidArgumentException`
that names the key. Details:

- `worker-limit` is 1 to 16.
- `queue-limit` (default 10000) is the most queries that may wait for a connection or an answer at once. Beyond it a
  query fails with a transient `SqlException` instead of growing the queue without bound.
- Quote a numeric password in YAML (`password: "1234"`), a bare number is rejected so that it cannot change silently.
- A relative `sqlite.file` must stay inside the data folder (no `..` escape); use an absolute path to put it elsewhere.
- The password is hidden from `var_dump()` and from exception messages.

### Open and close

```php
use kim\present\libdb\Database;
use pocketmine\plugin\PluginBase;
use SOFe\AwaitGenerator\Await;

final class MyPlugin extends PluginBase{
    private Database $db;

    protected function onEnable() : void{
        $this->saveDefaultConfig();
        $this->db = Database::create($this, $this->getConfig()->get("database"));

        Await::f2c(function() : \Generator{
            yield from $this->db->entities(User::class)->createTable();
        });
    }

    protected function onDisable() : void{
        $this->db->close(); // waits for the pending queries, then closes the connections
    }
}
```

You can also build the config in code: `DatabaseConfig::sqlite("data.sqlite")` or
`DatabaseConfig::mysql("127.0.0.1", "root", "", "myplugin", port: 3306, workers: 2)`.

### Quick start: entities

An entity is a row as an object, and its class is all you write. Public properties are the columns, attributes add
what the types cannot say. libdb builds the table from the class, so there is no table class, no SQL and no mapping.

```php
use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Index;
use kim\present\libdb\entity\attribute\Table;
use kim\present\libdb\entity\attribute\Transient;
use kim\present\libdb\entity\attribute\Unique;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

enum Rank : string{
    case MEMBER = "member";
    case ADMIN = "admin";
}

#[Table("users")]
final class User extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(32), Unique]
    public string $name;
    #[Index]
    public int $coins = 0;
    public ?string $nick = null;
    public Rank $rank = Rank::MEMBER; // a backed enum is stored as its value
    /** @var list<string> */
    public array $tags = []; // stored as JSON
    #[Transient]
    public int $cacheOnly = 0; // not stored
}
```

```php
$repo = $db->entities(User::class); // EntityRepository<User>
yield from $repo->createTable();    // CREATE TABLE and CREATE INDEX IF NOT EXISTS, from the class

// create: a plain object, a plain constructor
$steve = new User();
$steve->name = "Steve";
$repo->persist($steve);      // queued. The INSERT goes out at the end of the tick, with the other new users
$alex = new User();
$alex->name = "Alex";
yield from $repo->add($alex); // or insert now and wait: $alex->id is filled in

// read
$user = yield from $repo->findById($alex->id);         // ?User. Answered from memory if it is loaded
$admins = yield from $repo->findBy(["rank" => Rank::ADMIN], orderBy: ["coins" => "DESC"], limit: 10); // list<User>
$one = yield from $repo->findOneBy(["name" => "Steve"]); // ?User
$count = yield from $repo->count(["rank" => Rank::ADMIN]);
$all = yield from $repo->findAll();

// change: assign as usual. Nothing is sent now, the UPDATE (changed columns only) goes out at the end of the tick
$user->coins += 10;
$user->tags[] = "vip"; // arrays are tracked too

yield from $repo->save($user);    // optional: send this entity's change now and wait
yield from $repo->refresh($user); // reload from the database, drops unsent changes
yield from $repo->remove($user);  // DELETE now. $user is detached: reading works, changing it throws
yield from $repo->flush();        // send everything of this repository now

// more
$repo->isStored($user);                       // true if loaded or inserted, and not removed, evicted or closed
$player = yield from $repo->findOrNew(["name" => "Steve"], fn(User $u) => $u->coins = 100); // stored, or new and queued
$deleted = yield from $repo->deleteBy(["rank" => Rank::MEMBER]); // int: DELETE ... WHERE, loaded matches are detached
$repo->evict($user);                          // forget the object (it must be saved); the next load makes a new one
```

Everything that is waiting at the end of a tick, changes and new rows of every repository, is sent as **one batch**:
one trip to the worker and one transaction. Rows of the same shape share one multi-row `INSERT`, and an `UPDATE` only
sets the columns you changed (on MySQL, rows that changed the same columns share one `UPDATE ... CASE`). The finders
(`findBy()`, `findOneBy()`, `findAll()`, `count()`, a `findById()` miss, `refresh()` and the `query()` of a repository)
first wait for the writes that are on their way and send the ones that are waiting, so a query always sees your own
changes, also with several MySQL connections. Their SQL is built once per shape and reused.

How a class is read:

| Property                       | Column on SQLite / MySQL                                                              |
|--------------------------------|---------------------------------------------------------------------------------------|
| `int`                          | `INTEGER` / `INT`, or `BIGINT` with `#[Long]`                                         |
| `float`                        | `REAL` / `DOUBLE`                                                                     |
| `bool`                         | `INTEGER` / `TINYINT(1)`                                                              |
| `string`                       | `TEXT` / `VARCHAR(255)`, or `#[Varchar(n)]`, `#[Text]` (`TEXT`), `#[Blob]` (`BLOB` / `LONGBLOB`) |
| `array`                        | JSON (`TEXT` / `JSON`), read back as an array                                         |
| backed enum                    | its value: `TEXT` / `VARCHAR(64)` for string enums, `INTEGER` / `INT` for int enums   |
| `?T`                           | the column of `T`, nullable                                                           |

- Attributes (all in `kim\present\libdb\entity\attribute`): `#[Table("name")]` on the class (the default is the class
  name in snake case), `#[Id]` on exactly one property, `#[AutoIncrement]`, `#[Column("name")]` to rename,
  `#[Varchar]`, `#[Text]`, `#[Blob]`, `#[Long]`, `#[Json]`, `#[Unique]`, `#[Index]`, `#[UniqueIndex]`, `#[Transient]`.
  `#[Index("group")]` on several properties makes one composite index, in declaration order. `#[UniqueIndex]` works the
  same
- A default value in the class (`public int $coins = 0;`) is the `DEFAULT` of the column when it is a number, string,
  bool or enum, and it is what a new object starts with. Only public, non-static properties are stored. Other
  properties, and `#[Transient]` ones, are yours
- A class that cannot be mapped (no `#[Id]`, an `object` property, a readonly property other than the id, ...) throws a
  `LogicException` that names the property, the first time the class is used
- A persisted property without a default must be set before `persist()` (`#[AutoIncrement]` ids are filled in by the
  insert). The id can be `readonly` and set by the constructor, and it cannot be changed once the entity is stored
- Once an entity is stored (`add()`, a flush, or loaded from the database), assigning a value of the wrong type throws
  an `InvalidArgumentException`, and assigning the value it already has changes nothing
- Loading a row twice gives the same object, so a change made through one reference is seen by the other. A query never
  overwrites an object that is already loaded: call `refresh()` if something else changed the row. Entities are held
  weakly, so an object nobody references can be loaded again later
- Loaded objects are created without running your constructor, so `#[Transient]` fields and anything your constructor
  prepares are not set up. Override the protected `onLoad()` of `Entity` for that: it runs after a row was loaded and
  after `refresh()`, never for objects you created yourself. Stored entities cannot be cloned
- A scalar property is read as a copy: `$r = &$user->coins; $r = 999;` changes `$r` only. Arrays are handed out by
  reference so `$user->tags[] = "x"` works; libdb compares the JSON of an array that was handed out at the next flush.
  Do not keep a reference to an array property across ticks (read the property again when you change it), and note
  that a detached entity always returns a copy
- One object can be persisted by one repository only. Persisting it again, into another repository or a transaction,
  throws a `LogicException`
- The end-of-tick flush exists with `Database::create()`. With `Database::createDirect()` nothing is scheduled: call
  `flush()`, `save()`, `add()`, `$db->flush()`, `$db->waitAll()` or `$db->close()`. `waitAll()` and `close()` flush first
- A batch is all or nothing. What happens to a failed one depends on why it failed, and every failure names the
  entities in an `EntityFlushException` (`getDropped()`, `getRetained()`, `getQueued()`; the database error is its
  previous exception). From `flush()`, `save()` and `add()` you get it thrown, the flush of the tick logs it, and
  `close()` throws it for what could not be saved:
  - the database **rejected** a statement (a duplicate name, say): libdb sends the statements one by one, so one bad
    row does not hold up the others. A rejected `INSERT` is dropped, the object is a plain object again. A rejected
    `UPDATE` keeps its change and is sent again by the next explicit `flush()` or `save()` (the flush of the tick
    leaves it alone, or every tick would fail again)
  - the failure was **temporary** (`SqlException::isTransient()`: lock timeout, deadlock, a lost connection): the batch
    is not split, also for `save()` and `add()`. New entities stay queued and changed ones stay unsaved (the exception
    you get says they will be retried), and libdb flushes again after 20 ticks, then 40 and 80, never waiting more
    than 100 ticks (5 seconds). A change made in the meantime does not wait that long: the next flush is at most one
    second after the failure, however much changes, so a database that is down is tried about once a second
  - an **internal error** (a `LogicException` of libdb or of the way it was used) is never treated as a rejected
    write: the entities are kept and sent again like after a temporary failure
  - the outcome is **unknown** (`isOutcomeUnknown()`: the connection broke while the server worked): an `INSERT` that
    may have gone through is dropped and named, never repeated; an `UPDATE` is idempotent and is retried

  Inside a transaction the batch is rolled back to where it started and the error is thrown to your body, which decides
  what happens to the transaction
- An entity that a running transaction has loaded or enlisted belongs to that transaction until it ends: everything that
  changes it meanwhile, including code outside the transaction, is written by the transaction and undone by its
  rollback (the values go back to what they were before the transaction). Keep other code away from such entities.
  `save()`, `remove()` and `refresh()` on the database repository wait for the transaction to end instead of failing
  (from inside a transaction body they throw, because the body would wait for itself). If a flush of the database is on
  its way for an entity that a transaction then commits, libdb notices and sends the committed value again, so a
  transaction is never overwritten by an older flush
- After `$db->close()` the loaded entities can be read, but changing, persisting or saving one throws a
  `LogicException` ("The database is closed")

#### Player data: load on join, save on quit

```php
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Table;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use SOFe\AwaitGenerator\Await;

#[Table("player_data")]
final class PlayerData extends Entity{
    #[Id, Varchar(36)]
    public string $uuid;
    public int $coins = 0;
    public int $joins = 0;
}

final class DataListener implements Listener{
    /** @var array<string, PlayerData> */
    private array $data = [];

    public function __construct(private readonly Database $db){}

    public function onJoin(PlayerJoinEvent $event) : void{
        $player = $event->getPlayer();
        Await::f2c(function() use ($player) : \Generator{
            $uuid = $player->getUniqueId()->toString();
            // the stored row, or a new object that is inserted at the end of the tick
            $data = yield from $this->db->entities(PlayerData::class)->findOrNew(["uuid" => $uuid]);
            if(!$player->isConnected()){
                return; // left while the row was loading
            }
            $data->joins++;
            $this->data[$uuid] = $data;
        });
    }

    public function onQuit(PlayerQuitEvent $event) : void{
        $uuid = $event->getPlayer()->getUniqueId()->toString();
        $data = $this->data[$uuid] ?? null;
        unset($this->data[$uuid]);
        if($data !== null){
            // changes are sent by the flush of the tick; evict() would need them saved first
            Await::f2c(function() use ($data) : \Generator{
                $repo = $this->db->entities(PlayerData::class);
                yield from $repo->save($data);
                $repo->evict($data); // free the memory, the next join loads the row again
            });
        }
    }
}
```

Auto increment ids of queued rows: on SQLite the ids of one multi-row `INSERT` are consecutive and libdb computes them
from the last one. MySQL may skip ids inside a multi-row `INSERT` (`auto_increment_increment`, `innodb_autoinc_lock_mode`),
so on MySQL every new row that needs a generated id gets its own statement. They still travel in the same batch.

Inside a transaction use `$tx->entities(User::class)`. It shares the objects of `$db->entities(User::class)`: a row that
is already loaded is the same object in both, so there is no second copy to go stale. What you change through `$tx`
and the entities you persist through it are sent in one batch right before `COMMIT`, never at the end of the tick.
When the transaction commits there is nothing more to do, the objects are the same ones. When it is rolled back, the
entities it touched get back the values they had before it (and their unsent changes), entities it loaded or inserted
are detached because the database no longer agrees with them, and entities it removed are alive again. One entity can
be used by one running transaction at a time: another one that touches it throws a `LogicException`.

```php
use kim\present\libdb\Transaction;

yield from $db->transaction(function(Transaction $tx) : \Generator{
    $user = yield from $tx->entities(User::class)->findById(1);
    $user->coins -= 50; // sent before COMMIT, restored if the body throws
});
```

For the special cases, an entity still works with the query DSL below: `$repo->column("coins")` gives the typed column,
`$repo->query()` a `SelectQuery` of every column, and `$repo->wrapRows($rows)` turns its rows into entities.

```php
$coins = $repo->column("coins");
$rows = yield from $repo->query()->where($coins->gt(100))->orderBy($coins->desc())->fetchAll();
$rich = $repo->wrapRows($rows); // list<User>, the loaded ones are reused
```

### Advanced: tables and queries

Entities cover the common case. For joins, aggregates, upserts, existing schemas or raw SQL, describe a table with a
class of its own and use the query builders. Both ways share the same connection, dialects and transactions.

#### Define a table

A table is a class whose properties are its columns. Define it once and share the instance.

```php
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\ReferenceOption;
use kim\present\libdb\schema\Table;

final class Users extends Table{
    /** @var Column<int> */
    public readonly Column $id;
    /** @var Column<string> */
    public readonly Column $name;
    /** @var Column<int> */
    public readonly Column $coins;
    /** @var Column<string|null> */
    public readonly Column $nick;

    public function __construct(){
        parent::__construct("users");
        $this->id = $this->integer("id")->autoIncrement()->primaryKey();
        $this->name = $this->varchar("name", 32)->unique();
        $this->coins = $this->integer("coins")->default(0);
        $this->nick = $this->varchar("nick", 32)->nullable();
        $this->index($this->coins);
    }
}

final class Posts extends Table{
    /** @var Column<int> */
    public readonly Column $id;
    /** @var Column<int> */
    public readonly Column $userId;
    /** @var Column<string> */
    public readonly Column $title;

    public function __construct(Users $users){
        parent::__construct("posts");
        $this->id = $this->long("id")->autoIncrement()->primaryKey();
        $this->userId = $this->integer("user_id")->references($users->id, ReferenceOption::CASCADE);
        $this->title = $this->varchar("title", 100);
    }
}
```

- Column types : `integer`, `long`, `float`, `double`, `bool`, `varchar($name, $length)`, `text`, `blob`, `json`
  (stored as JSON, read as an array) and `enum($name, MyEnum::class)` (for backed enums)
- Column options : `primaryKey()`, `autoIncrement()`, `unique()`, `default($value)`, `nullable()`,
  `references($column, ReferenceOption::CASCADE)`
- Table options : `index(...$columns)`, `uniqueIndex(...$columns)`, `primaryKey(...$columns)` for composite keys

The examples below run inside a generator, for example the `Await::f2c()` body above, with `$db` being your `Database`.

#### Select

```php
$u = $users;

// every column, filtered, sorted and limited
$rows = yield from $db->select($u)
    ->where($u->coins->gte(100))
    ->where($u->nick->isNotNull()) // a second where() must hold as well
    ->orderBy($u->coins->desc(), $u->name)
    ->limit(10, 20) // 10 rows, skipping 20
    ->fetchAll();

foreach($rows as $row){
    $name = $row->get($u->name);   // string
    $nick = $row->get($u->nick);   // string|null
}

$one = yield from $db->select($u, $u->name)->where($u->id->eq(1))->fetchOne(); // ResultRow|null
$count = yield from $db->select($u)->where($u->coins->gt(0))->count();         // int
$exists = yield from $db->select($u)->where($u->name->eq("Steve"))->exists();  // bool
```

Conditions are built from the column: `eq`, `neq`, `lt`, `lte`, `gt`, `gte`, `between`, `inList`, `notInList`, `isNull`,
`isNotNull` and `like`. Combine them with `Op::and(...)`, `Op::or(...)` and `Op::not()` from `kim\present\libdb\expr\Op`.

#### Insert, update, delete

```php
// insert() returns the generated id
$id = yield from $db->insert($u)->set($u->name, "Steve")->set($u->coins, 100)->execute();

// update() and delete() return the number of changed rows
$changed = yield from $db->update($u)
    ->set($u->coins, $u->coins->plus(50)) // coins = coins + 50, done in the database
    ->where($u->id->eq($id))
    ->execute();

yield from $db->delete($u)->where($u->coins->lt(0))->execute();
```

`update()` and `delete()` without a `where()` throw a `LogicException`, so a forgotten condition cannot wipe a table.
Say it on purpose with `->all()`.

#### Upsert and batch insert

```php
use kim\present\libdb\expr\Op;
use kim\present\libdb\query\InsertRow;

// insert, or add to the existing row when the name is taken
yield from $db->upsert($u, $u->name)
    ->set($u->name, "Steve")
    ->set($u->coins, 10)
    ->update($u->coins, $u->coins->plus(Op::excluded($u->coins))) // excluded = the value that was not inserted
    ->execute();

// many rows, split into several statements when needed. Returns the number of inserted rows
$inserted = yield from $db->batchInsert($u, ["Alex", "Alice"], function(InsertRow $row, string $name) use ($u) : void{
    $row->set($u->name, $name);
})->orIgnore()->execute(); // orIgnore() skips rows that already exist
```

Without `update()`, an upsert leaves the existing row as it is.

#### Joins and aggregates

```php
$p = $posts;

$rows = yield from $db->select($u, $u->name, $p->title)
    ->innerJoin($p, $p->userId->eq($u->id))
    ->orderBy($p->title)
    ->fetchAll();
// $row->get($u->name), $row->get($p->title)

// aggregates are expressions: keep them in a variable to read them back
$postCount = $p->id->count();
$rows = yield from $db->select($u, $u->name, $postCount)
    ->leftJoin($p, $p->userId->eq($u->id))
    ->groupBy($u->name)
    ->having($postCount->gt(0))
    ->fetchAll();
echo $rows[0]->get($postCount); // int

$total = $u->coins->sum();
$row = yield from $db->select($u, $total)->fetchOne();
```

Available aggregates: `count()`, `countDistinct()`, `sum()`, `avg()`, `min()` and `max()`.

#### Raw SQL

When the DSL is not enough, write SQL yourself. Use `?` for a list of parameters or `:name` for a map, never both in one
query. Parameters are always bound, never pasted into the SQL.

```php
$rows = yield from $db->raw("SELECT name, coins FROM users WHERE coins >= :min ORDER BY coins DESC", ["min" => 100])->fetchAll();
// list<array<string, int|float|string|null>>, e.g. [["name" => "Steve", "coins" => 150]]

$row = yield from $db->raw("SELECT * FROM users WHERE id = ?", [1])->fetchOne(); // array|null
$changed = yield from $db->raw("UPDATE users SET coins = 0 WHERE id = ?", [1])->execute(); // affected rows
$id = yield from $db->raw("INSERT INTO users (name) VALUES (?)", ["Steve"])->insert();    // generated id
yield from $db->raw("DELETE FROM users")->run(); // no result needed

// one SQL per dialect, picked by the connected database
$rows = yield from $db->raw([
    "sqlite" => "SELECT name FROM users WHERE name LIKE ? || '%'",
    "mysql" => "SELECT name FROM users WHERE name LIKE CONCAT(?, '%')",
], ["St"])->fetchAll();
```

Failures throw `SqlException`, and `getSql()` returns the statement that failed.

### Transactions

```php
use kim\present\libdb\Transaction;

$moved = yield from $db->transaction(function(Transaction $tx) use ($u) : \Generator{
    yield from $tx->update($u)->set($u->coins, $u->coins->minus(50))->where($u->name->eq("Steve"))->execute();
    yield from $tx->update($u)->set($u->coins, $u->coins->plus(50))->where($u->name->eq("Alex"))->execute();
    return 50; // becomes the result of transaction()
});
```

The transaction commits when the body returns and rolls back when it throws, and the exception reaches your `try` /
`catch`.

> [!WARNING]
> Inside the body, run every query on `$tx`, never on `$db`. A transaction holds one connection until it ends, and a
> query sent to `$db` waits for a free one. With SQLite there is only one worker, so the body would wait for itself.
> libdb refuses it with a `LogicException` before it waits: any query, `$db->flush()`, finder or other repository call
> on the database that would have to wait for the transaction (or for a flush that is queued behind it) throws, and
> the entities that were queued are not lost. With several MySQL workers, a call that finds a free connection is not
> an error, but still not what you want: it is not part of the transaction.

`$tx` offers the same builders as `$db`: `select`, `insert`, `update`, `delete`, `upsert`, `batchInsert` and `raw`, and
`$tx->entities()` for entities (see the quick start).
Do not keep `$tx` after the body ends, it throws a `LogicException`.

### Errors, ordering and shutdown

- `SqlException` carries the failed SQL, the driver error code (`getErrorCode()`), `isTransient()` (lock timeout, deadlock,
  a dropped connection, a worker that is not running: running the same work again later can succeed) and
  `isOutcomeUnknown()` (the connection broke while the server was working, so the statement may have been applied; a lost
  `COMMIT` is the typical case). Never re-run an outcome-unknown statement blindly.
- MySQL reconnects once when the connection was already gone before a statement was sent (error 2006) and the connection
  was not inside a transaction. A connection lost during a statement (2013) is never retried. A connection lost inside
  a transaction aborts it: every later statement of that transaction fails, `COMMIT` fails, and the rollback that ends
  it does nothing (the server rolled it back already). Nothing runs on the new connection as if it were still in the
  transaction.
- A worker thread that crashes is noticed within half a second: its running queries fail with `isOutcomeUnknown()`, and the
  worker is replaced (at most 3 times in a row per connection; a replacement that runs for ten minutes gives the
  connection its restarts back). A transaction that was running on it is aborted.
- Using `$db` instead of the given `Transaction` inside a `transaction()` body throws a `LogicException` rather than
  waiting forever for the transaction that waits for it.
- Only queries you await in sequence are ordered. With several MySQL workers, two queries you start without awaiting the
  first may run on different connections and finish in either order.
- `close()` fails whatever still waits for a connection with a `SqlException` ("The database is closed").
- SQLite runs on one connection in WAL mode with `synchronous = NORMAL`; reads queue behind writes. A read-only connection
  pool is not implemented.
- A DSL `inList()` with more than 1000 values is sent as is; SQLite and MySQL accept it, but split huge lists yourself.

### Schema and migrations

`createMissing()` creates the tables and their indexes when they do not exist yet. List a referenced table before the
tables that reference it.

```php
yield from $db->createMissing($users, $posts);
```

`$db->entities(User::class)->createTable()` does the same for an entity class. It never alters an existing table. For changes after release, use `migrate()`: each step runs once, in its own
transaction, in ascending version order, and the applied versions are stored per name in a `libdb_migrations` table.

```php
$version = yield from $db->migrate("myplugin", [
    1 => function(Transaction $tx) : \Generator{
        yield from $tx->raw("ALTER TABLE users ADD COLUMN level INTEGER NOT NULL DEFAULT 1")->run();
    },
    2 => function(Transaction $tx) use ($users) : \Generator{
        yield from $tx->update($users)->set($users->coins, $users->coins->plus(10))->all()->execute();
    },
]); // the highest applied version
```

> [!NOTE]
> MySQL commits implicitly after every DDL statement (`CREATE`, `ALTER`, ...), so a step that fails after its DDL
> keeps that DDL. Keep one DDL change per step on MySQL, and make steps safe to repeat when you can.

### Without await-generator

The queries are generators, so a plugin that prefers callbacks can start them with `Await::g2c()`:

```php
use SOFe\AwaitGenerator\Await;

Await::g2c(
    $db->select($users)->where($users->coins->gte(100))->fetchAll(),
    function(array $rows) : void{
        $this->getLogger()->info(count($rows) . " rich players");
    },
    function(\Throwable $e) : void{
        $this->getLogger()->error($e->getMessage());
    }
);
```

The completion and error arguments of `g2c()` are deprecated in await-generator. Wrapping the query in a generator with
a `try` / `catch`, as in the other examples, is the supported form.

-----

## 🔁 Moving from libasynql

| libasynql                                       | libdb                                                                              |
|-------------------------------------------------|------------------------------------------------------------------------------------|
| `config.yml` `database:` section                 | Works as it is. Pass it to `Database::create($this, $config->get("database"))`      |
| `libasynql_version` key                          | Not needed, it is ignored                                                          |
| `libasynql::create()` and `DataConnector`        | `Database::create()` and `Database`                                                |
| `$connector->close()`                            | `$db->close()`                                                                     |
| SQL files and `executeSelect("name", $args)`     | Table objects and `$db->select(...)`, or `$db->raw($sql, $args)->fetchAll()`        |
| `executeInsert()` (returns the insert id)        | `$db->insert(...)->execute()` or `$db->raw(...)->insert()`                         |
| `executeChange()` (returns affected rows)        | `$db->update(...)->execute()` or `$db->raw(...)->execute()`                        |
| `executeGeneric()`                               | `$db->raw(...)->run()`, or `$db->createMissing(...)` for tables                    |
| `-- #  :name` placeholders, `-- #  { dialect` blocks | `:name` placeholders in `raw()`, and a per-dialect array `["sqlite" => ..., "mysql" => ...]` |
| callbacks                                        | await-generator, or `Await::g2c()` as shown above                                  |

The quickest way over is to keep your SQL: paste each statement into `$db->raw()`, then move queries to the DSL one at a
time. libasynql's SQL file syntax (`-- #` comments) is not read by libdb, and there is no `{`/`}` variable substitution
for identifiers, so build table and column names through `Table` objects.

-----

## 🧪 Development

```sh
composer install --ignore-platform-req='ext-*'
composer analyse
composer test
```

The server's native extensions are not needed for the tests, so `ext-*` requirements are ignored on install.

-----

## 📄 License

Distributed under the **MIT** License. See [LICENSE][license-url] for more information.



[packagist-badge]: https://img.shields.io/packagist/v/presentkim/libdb.svg?style=for-the-badge

[packagist-url]: https://packagist.org/packages/presentkim/libdb

[ci-badge]: https://img.shields.io/github/actions/workflow/status/presentkim-pm/libdb/ci.yml?branch=main&style=for-the-badge

[ci-url]: https://github.com/presentkim-pm/libdb/actions/workflows/ci.yml

[stars-badge]: https://img.shields.io/github/stars/presentkim-pm/libdb.svg?style=for-the-badge

[license-badge]: https://img.shields.io/github/license/presentkim-pm/libdb.svg?style=for-the-badge

[stars-url]: https://github.com/presentkim-pm/libdb/stargazers

[issues-url]: https://github.com/presentkim-pm/libdb/issues

[license-url]: https://github.com/presentkim-pm/libdb/blob/main/LICENSE

[axolotl-url]: https://github.com/axolotl-pm/PocketMine-MP

[plugin-template-url]: https://github.com/presentkim-pm/plugin-template

[libasynql-url]: https://github.com/poggit/libasynql

[await-generator-url]: https://github.com/SOF3/await-generator
