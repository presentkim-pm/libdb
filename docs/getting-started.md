# Getting started

**What you will learn:** how to build a complete plugin with libdb: a per-player coin balance and a list of homes. You
will load data on join, save it on quit, handle errors and close the database on shutdown. The page also explains
`await-generator`, which libdb uses for every query.

This page uses one example plugin, "CoinsHomes", everywhere in the docs. Its code lives in
[`tests/docs/coinshomes`](../tests/docs/coinshomes) and is analysed by PHPStan on every build, so it compiles as shown.
If you want something smaller first, try the [quick start in the README](../README.md#-quick-start): one entity and one listener.
Words that you may not know (*tick*, *flush*, *batch*, *managed*, *identity map*) are explained in the
[Glossary](glossary.md).

## Before you start

- **PHP 8.4.** libdb needs it, so your server must run PHP 8.4: run `php -v` on the server to check. Many hosts still ship PHP 8.2 or 8.3 with PocketMine-MP
  5: ask your host, or use a PocketMine build that bundles 8.4 (for example
  [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP)).
- PHP extensions: `sqlite3` for SQLite, `mysqli` for MySQL. The server's own build already has `pmmpthread`.
- libdb is a *virion*: a library that is packed into your plugin's phar. See "Install" in the
  [README](../README.md#install). The easiest way is the
  [plugin template](https://github.com/presentkim-pm/plugin-template), which does the packing for you.

## await-generator in 2 minutes

A database is slow compared to a server tick (50 ms), so libdb never makes the server wait for it. You start a query
and the answer comes back later. [await-generator](https://github.com/SOF3/await-generator) lets you write that as
normal-looking code.

```php
use SOFe\AwaitGenerator\Await;

Await::f2c(function() : \Generator{
    $user = yield from $repo->findOneBy(["name" => "Steve"]); // the function pauses here
    $this->getLogger()->info("found " . $user?->name);        // and continues here, when the answer is back
});
```

- A function that contains `yield` or `yield from` is a **generator**. Calling it does not run it. It only gives you a
  `\Generator` object. Something has to drive that object.
- `Await::f2c(fn)` ("function to callback") calls your function, runs it until it needs to wait, and returns at once.
  The rest of the function runs later, on the server thread, when the answer has arrived. Use it at the places where
  PocketMine calls you: `onEnable`, event handlers, commands.
- `yield from <libdb call>` waits for the answer and gives you the result. It is only legal inside such a generator
  function. Use `Await::g2c($generator)` if you already hold a generator instead of a function.
- Everything libdb returns that needs the database (`findById()`, `save()`, `$db->raw(...)->fetchAll()`,
  `transaction()`, ...) is a generator. Its docblock says `Generator<..., T>`: `T` is what `yield from` gives you.
- **Errors** are exceptions, thrown at the `yield from`. Put the `try` / `catch` **inside** the generator function,
  around the `yield from`. A `try` around `Await::f2c(...)` does not catch them, because by then the function has
  already returned. An exception that nobody catches inside is rethrown by await-generator as an `AwaitException`
  into whatever code resumed the function (the server logs it as a crashed task).
- **If you forget `yield from`** on a query, nothing happens: the generator is never run, so the query is never sent.
  libdb cannot warn you about it.
  The entity write methods are the one exception: `persist()`, `add()`, `save()`, `remove()` and `deleteBy()` register
  their change when you call them. Without `yield from` the change is still written (with the batch at the end of the
  tick), you just do not see its result or its error. See [Entities](entities.md#when-is-sql-sent).
- You never need a callback style. If you cannot use await-generator at all, `$db->async($generator)->then($ok, $err)`
  works too, see [Queries](queries.md#without-await-generator).

## 1. The files

```
CoinsHomes/
  plugin.yml
  resources/config.yml
  src/coinshomes/Main.php
  src/coinshomes/PlayerData.php
  src/coinshomes/Home.php
```

`plugin.yml`:

```yaml
name: CoinsHomes
version: 1.0.0
api: 5.0.0
main: coinshomes\Main
commands:
  coins:
    description: Show your coins, or add some (a demo)
    usage: /coins [add <amount>]
  sethome:
    description: Save your position as a home
    usage: /sethome [name]
  home:
    description: Teleport to a home
    usage: /home [name]
  homes:
    description: List your homes
    usage: /homes
```

`resources/config.yml`. It must be in `resources/` so that `saveDefaultConfig()` can copy it to the data folder. The
`database:` section is what you pass to libdb. Every key is described in [Configuration](configuration.md).

```yaml
database:
  # "sqlite" or "mysql"
  type: sqlite
  sqlite:
    # relative to the plugin data folder
    file: data.sqlite
  mysql:
    host: 127.0.0.1
    port: 3306
    username: root
    password: ""
    schema: coinshomes
  # MySQL only: how many connections to open. SQLite always uses one
  worker-limit: 2
```

## 2. The entities

An entity is a class whose public properties are the columns of a table. libdb creates the table from it.

```php
namespace coinshomes;

use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

/** One row per player. */
#[TableName("player_data")]
final class PlayerData extends Entity{
    #[Id, Varchar(36)]
    public string $uuid;
    public int $coins = 0;
}
```

One row per player: the uuid is the id and the coins are a number. A player has **many** homes, so `Home` cannot use the
owner as its id (an entity has exactly one `#[Id]`). It gets a made-up number instead, and the owner is a plain column.

```php
namespace coinshomes;

use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\UniqueIndex;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

/** Many rows per player: the id is a number that the database makes up, a player owns the homes with their uuid. */
#[TableName("homes")]
final class Home extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    // one unique index over both columns: a player cannot have two homes with the same name, and the index also
    // serves "all homes of this owner" because owner is its first column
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

The unique index on `(owner, name)` does two jobs: a player cannot have two homes with one name, and "all homes of this
owner" is fast because `owner` is the first column of the index. More in [Entities](entities.md#many-rows-per-player).

## 3. Main.php: the whole file

This is the complete `src/coinshomes/Main.php`, with every `use` line, ready to copy. The parts are explained below it.
The namespaces to remember: the database, the config and `DatabaseException` are in `kim\present\libdb`, entities and
`EntityFlushException` in `kim\present\libdb\entity`.

```php
namespace coinshomes;

use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\entity\EntityFlushException;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\world\Position;
use SOFe\AwaitGenerator\Await;

final class Main extends PluginBase implements Listener{
    private Database $db;
    /** @var array<string, PlayerData> the loaded rows of the players that are online, by uuid */
    private array $players = [];

    protected function onEnable() : void{
        $this->saveDefaultConfig();
        try{
            $this->db = Database::create($this, $this->getConfig()->get("database"));
        }catch(InvalidArgumentException $e){
            $this->getLogger()->error("Bad database config: " . $e->getMessage());
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        // failures that nobody awaits end up here (and in the log): the flush at the end of a tick, for example
        $this->db->onError(function(DatabaseException $e) : void{
            $this->getLogger()->error("Database: " . $e->getMessage());
        });

        // Start it now and do not wait for it: finders and writes of an entity class wait for its createTable() on
        // their own, so a player who joins meanwhile is safe. Await it only to learn that it failed.
        Await::f2c(function() : Generator{
            try{
                yield from $this->db->entities(PlayerData::class)->createTable();
                yield from $this->db->entities(Home::class)->createTable();
            }catch(DatabaseException $e){
                $this->getLogger()->error("Cannot create the tables: " . $e->getMessage());
                $this->getServer()->getPluginManager()->disablePlugin($this);
            }
        });
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
    }

    protected function onDisable() : void{
        if(!isset($this->db)){
            return;
        }
        try{
            // writes the unsaved changes of the players who are still online too, then blocks until they are written
            $this->db->close();
        }catch(EntityFlushException $e){
            $this->getLogger()->error("Not everything was saved: " . $e->getMessage());
        }
    }

    public function onJoin(PlayerJoinEvent $event) : void{
        $player = $event->getPlayer();
        $uuid = $player->getUniqueId()->toString();
        Await::f2c(function() use ($player, $uuid) : Generator{
            try{
                $data = yield from $this->db->entities(PlayerData::class)->findOrCreate(["uuid" => $uuid]);
            }catch(DatabaseException $e){
                $this->getLogger()->error("Cannot load the data of " . $player->getName() . ": " . $e->getMessage());
                return;
            }
            if(!$player->isConnected()){
                return; // left while the row was loading
            }
            $this->players[$uuid] = $data;
        });
    }

    public function onQuit(PlayerQuitEvent $event) : void{
        $uuid = $event->getPlayer()->getUniqueId()->toString();
        $data = $this->players[$uuid] ?? null;
        unset($this->players[$uuid]);
        if($data === null){
            return;
        }
        Await::f2c(function() use ($data, $uuid) : Generator{
            $repo = $this->db->entities(PlayerData::class);
            try{
                yield from $repo->save($data); // make sure the change is written before the entity is forgotten
            }catch(DatabaseException $e){
                $this->getLogger()->error("Cannot save the data of " . $uuid . ": " . $e->getMessage());
                return;
            }
            // evict() returns false when a finder handed the object out again meanwhile: the player rejoined while
            // the quit was being saved, and the object stays in use
            if(!isset($this->players[$uuid])){
                $repo->evict($data);
            }
        });
    }

    public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
        if(!$sender instanceof Player){
            $sender->sendMessage("This command is for players");
            return true;
        }
        $uuid = $sender->getUniqueId()->toString();
        switch($command->getName()){
            case "coins":
                // A command answers at once, so it cannot wait for the database. The coins are read on every command, so
                // the row of each online player is kept in $players (loaded on join) and read from memory. A home is
                // used rarely, so the commands below query it each time instead of caching it.
                $data = $this->players[$uuid] ?? null;
                if($data === null){
                    $sender->sendMessage("Your data is still loading");
                    return true;
                }
                if(($args[0] ?? "") === "add" && isset($args[1]) && ctype_digit($args[1])){
                    $data->coins += (int) $args[1]; // written at the end of the tick
                }
                $sender->sendMessage("Coins: " . $data->coins);
                return true;
            case "sethome":
                $this->setHome($sender, $args[0] ?? "home");
                return true;
            case "home":
                $this->goHome($sender, $args[0] ?? "home");
                return true;
            case "homes":
                $this->listHomes($sender);
                return true;
        }
        return false;
    }

    private function setHome(Player $player, string $name) : void{
        $uuid = $player->getUniqueId()->toString();
        $position = $player->getPosition();
        Await::f2c(function() use ($player, $uuid, $name, $position) : Generator{
            try{
                // the row of this owner and name, or a new one that is inserted at the end of the tick
                $home = yield from $this->db->entities(Home::class)->findOrCreate(["owner" => $uuid, "name" => $name]);
                $home->world = $position->getWorld()->getFolderName();
                $home->x = $position->x;
                $home->y = $position->y;
                $home->z = $position->z;
                // write it now and wait, so that "saved" is true: without this the INSERT goes out at the end of the tick
                yield from $this->db->entities(Home::class)->save($home);
            }catch(DatabaseException $e){
                $this->getLogger()->error($e->getMessage());
                $player->sendMessage("Could not save the home");
                return;
            }
            $player->sendMessage("Home " . $name . " saved");
        });
    }

    private function goHome(Player $player, string $name) : void{
        $uuid = $player->getUniqueId()->toString();
        Await::f2c(function() use ($player, $uuid, $name) : Generator{
            try{
                $home = yield from $this->db->entities(Home::class)->findOneBy(["owner" => $uuid, "name" => $name]);
            }catch(DatabaseException $e){
                $this->getLogger()->error($e->getMessage());
                $player->sendMessage("Could not read the home");
                return;
            }
            if(!$player->isConnected()){
                return;
            }
            $world = $home === null ? null : $this->getServer()->getWorldManager()->getWorldByName($home->world);
            if($home === null || $world === null){
                $player->sendMessage("No home called " . $name);
                return;
            }
            $player->teleport(new Position($home->x, $home->y, $home->z, $world));
        });
    }

    private function listHomes(Player $player) : void{
        $uuid = $player->getUniqueId()->toString();
        Await::f2c(function() use ($player, $uuid) : Generator{
            try{
                $homes = yield from $this->db->entities(Home::class)->findBy(["owner" => $uuid], orderBy: ["name" => "ASC"]);
            }catch(DatabaseException $e){
                $this->getLogger()->error($e->getMessage());
                $player->sendMessage("Could not read your homes");
                return;
            }
            $names = array_map(static fn(Home $home) : string => $home->name, $homes);
            $player->sendMessage($names === [] ? "You have no homes" : "Homes: " . implode(", ", $names));
        });
    }
}
```

## 4. What the parts do

**Open, create the tables, close** (`onEnable`, `onDisable`)

- `Database::create($this, $config)` takes the **`database:` section** of your config, not the whole config. A missing
  or wrong key throws `InvalidArgumentException` with the name of the key, so catch it, log it and disable the plugin.
  The message is plain: for example `database section is missing or is not a map of settings` when you passed the whole
  config, or `mysql.password is a number, put it in quotes so that YAML keeps it as written (password: "1234")`.
- `createTable()` is asynchronous. It creates the table if it does not exist and checks an existing one
  ([Schema](schema.md)). You start it in `onEnable` and **do not have to wait for it**: finders and writes of that
  entity class wait for its `createTable()` on their own, so a player who joins while the table is still being created
  just waits a few milliseconds. The `try` / `catch` around it is only there to find out that it failed (a wrong
  password, a table that does not match the class), and then the plugin disables itself.
- In `onDisable`, `$this->db` is not set when the config was rejected, so check it first.
- `onError()` receives failures that nobody awaits, such as a flush at the end of a tick. They are also logged.
- `close()` in `onDisable` writes everything that is unsaved, **also the pending changes of the players who are still
  online**, waits for running queries and closes the connections. So the shutdown needs no extra save loop; the quit
  handler below is only about freeing memory and about not losing data while the server keeps running.
  **`close()` blocks the server thread** until that is done, with no time limit of its own (the MySQL `read-timeout`
  and `connect-timeout` bound each statement, see [the worst case](errors.md#how-long-can-shutdown-take)). It throws
  `EntityFlushException` when something could not be saved, and the database is closed anyway. Log it and carry on, as
  the example does. Use `DatabaseException` if you want one `catch` for everything, see [Errors](errors.md).

**Load on join, save on quit** (`onJoin`, `onQuit`)

- `findOrCreate(["uuid" => $uuid])` gives the stored row, or a **new** `PlayerData` with that uuid that is inserted at
  the end of the tick. The optional second argument is a function that sets properties of a *new* row only.
- The join handler is a generator, so the player may have left by the time the row is loaded: check `isConnected()`.
- On quit: libdb already saves changes at the end of every tick. `save()` is there so that the write has reached the
  database *before* `evict()`. `evict()` forgets the object to free memory and refuses (throws `LogicException`) if
  it still has an unsent change.
- `evict()` returns `false` when a finder handed the object out again in the meantime: the player rejoined while the
  quit was saving. Then the object stays in use, so it must not be dropped.
- If you never evict, nothing breaks: entities are held weakly, so an object that nobody references is garbage
  collected, and the next `findOrCreate` loads it again.

**Why coins are cached and homes are queried**

A command answers at once, it cannot wait for the database. `/coins` is used all the time, so the row of every online
player is **kept in memory**: loaded on join, kept in the `$players` map (the loaded entity *is* the cache, thanks to the
[identity map](glossary.md)), and read without a query. A home is used rarely (a few times per session),
so `/home`, `/homes` and `/sethome` simply **query** each time, and answer when the database does. You could cache homes
too, but then you have to keep the cache right when a home is added or removed; for rare data a query is simpler.
A command that runs before the coins are loaded says "still loading".

**Commands and homes** (`onCommand`, `setHome`, `goHome`, `listHomes`)

- `$data->coins += (int) $args[1];` is the whole "update". Assigning to a property of a stored entity marks it
  changed. libdb sends one `UPDATE` with the changed columns at the end of the tick, together with every other change
  of that tick. (`/coins add` is a demo, so that you can see a change; a real plugin changes coins from its own game
  logic.)
- A home is found or created by `["owner" => $uuid, "name" => $name]`. Assigning the position afterwards works for a
  found row and for a new, queued row alike.
- `setHome` ends with `yield from ...->save($home)` and sends "Home saved" only after it. Without the `save()` the
  message would come first and the INSERT would follow at the end of the tick, so a crash in between would lose a
  home the player was told about. Use this for anything the player must be able to rely on; for a change that does not
  matter if the last second is lost (the coins of `/coins add`), leave it to the end-of-tick batch.
- `findBy(["owner" => $uuid], orderBy: ["name" => "ASC"])` lists the homes.

## 5. Three common mistakes

| Mistake | What you see |
|---------|--------------|
| `try` around `Await::f2c(...)` instead of inside the function | the exception is not caught, the server logs `SOFe\AwaitGenerator\AwaitException: Unhandled async exception: <the message of your exception>` |
| calling a libdb method without `yield from` | nothing, the query is never sent (the entity write methods are the exception, see above) |
| passing the whole config to `Database::create()` | `InvalidArgumentException: database section is missing or is not a map of settings` |

## 6. Try it

1. Copy the plugin folder to `plugins/` (or pack it) and start the server. libdb creates
   `plugin_data/CoinsHomes/data.sqlite` the first time.
2. Join, run `/coins add 5`, then `/sethome base` and `/homes`. You should see `Coins: 5`, `Home base saved` and
   `Homes: base` (a new player starts with 0 coins).
3. Stop the server (`stop`, not a crash) and start it again. `/coins` and `/homes` still show your data.

With `type: mysql` the same code runs against a MySQL server. Nothing else changes.

## What to remember

| Do | Do not |
|----|--------|
| `try` / `catch (DatabaseException $e)` inside every generator that you start with `Await::f2c` | Put the `try` around `Await::f2c(...)` |
| `yield from` every libdb call that returns a `Generator` | Call it and drop the result |
| Pass the `database:` section to `Database::create()` | Pass the whole config, or `null` |
| Quote a numeric MySQL password in YAML (`password: "1234"`) | Write it bare, it is rejected |
| Wrap `close()` in `try` / `catch (EntityFlushException $e)` | Let `onDisable` fail on a flush error |
| Use `$tx`, not `$db`, inside `$db->transaction(...)` | Mix them, it throws `LogicException` |

## Next

- Everything about the config keys: [Configuration](configuration.md)
- Properties, attributes, types and what is sent when: [Entities](entities.md)
- Joins, aggregates and raw SQL: [Queries](queries.md)
- What libdb promises about entity writes: [Guarantees](entities.md#guarantees)
- How fast it is and how to size it: [Performance](performance.md)
- Every public method: [API reference](reference.md)
- Words you may not know yet: [Glossary](glossary.md)
