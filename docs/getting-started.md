# Getting started

**What you will learn:** how to build, pack and run a complete plugin with libdb: a per-player coin balance (earned by
breaking blocks) and a list of homes. The data is loaded when the player joins, saved when they leave, errors are
handled and the database is closed on shutdown. The page also explains `await-generator`, which libdb uses for every
query.

**Recommended setup for beginners:** [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP) 5.51 or
newer, started with the PocketMine **PHP 8.4** binary (see [Getting PHP 8.4](#getting-php-84)). That is the combination
that libdb's CI runs on a real server: libdb is developed and tested on axolotl-pm 5.51+, Composer allows any PocketMine-MP 5, and
stock PocketMine is not tested. **If you run stock `pmmp/PocketMine-MP`:** the plugin of this page has no
axolotl-specific code and Composer accepts it (libdb requires `pocketmine/pocketmine-mp ^5.0`), so it can work **if** the
PHP that starts the server is 8.4 or newer. Check with `-v`; on an older PHP libdb refuses to load. Nobody tests libdb
on stock PocketMine, so try it on a copy of your server first and read [Compatibility](compatibility.md).

This page is the **one** beginner path: every file of the plugin "CoinsHomes" is shown whole, so you do not need the
repository. Words you may not know (*tick*, *tick flush*, *virion*, ...) are explained where they first appear and in the
[Glossary](glossary.md). All pages are listed in the [documentation index](README.md).

## Contents

- [Fast path](#fast-path-from-nothing-to-a-running-plugin), [Before you start](#before-you-start),
  [Getting PHP 8.4](#getting-php-84), [await-generator in 2 minutes](#await-generator-in-2-minutes)
- [1. The files](#1-the-files), [2. The entities](#2-the-entities), [3. Main.php](#3-mainphp-the-whole-file),
  [4. What the parts do](#4-what-the-parts-do), [5. Build it and run it](#5-build-it-and-run-it)
- Optional: [Publishing your plugin](#publishing-your-plugin-optional), then
  [What to remember](#what-to-remember), [Next](#next) and [For contributors](#for-contributors)

## Fast path: from nothing to a running plugin

If you only want to see CoinsHomes run, do these eight steps. Each step says where the details are.

1. **Get PHP 8.4 for the server.** Run the PHP that starts your server with `-v`; it must print 8.4 or newer
   ([Getting PHP 8.4](#getting-php-84)). Your development computer needs PHP and [Composer](glossary.md#composer)
   too, but its PHP version does not matter much (see step 3).
2. **Create the plugin folder `CoinsHomes/`** and put in it the files of [section 1](#1-the-files),
   [section 2](#2-the-entities) and [section 3](#3-mainphp-the-whole-file) (`plugin.yml`, `resources/config.yml` and the
   three PHP files in `src/coinshomes/`), and the `composer.json` of [Step 0](#step-0-require-libdb-before-and-after-the-first-release).
3. **Install the libraries:** in the folder `CoinsHomes/` run
   `composer install --no-dev --ignore-platform-req=php --ignore-platform-req='ext-*'`. The two flags tell Composer not to
   check the PHP of *your computer* (its version, and extensions such as `pmmpthread` or `bcmath` that only the server's
   PocketMine PHP has); the server's PHP is what runs the plugin. On a computer that already has the PocketMine PHP 8.4,
   plain `composer install --no-dev` works too.
4. **Save `build.php`** from [Step 1](#step-1-build-the-phar) next to the folder `CoinsHomes/` (not inside it).
5. **Build the phar:** `php -d phar.readonly=0 build.php CoinsHomes CoinsHomes.phar`. It prints a line ending in
   `included: yes`.
6. **Drop `CoinsHomes.phar` into the `plugins/` folder** of the server and start the server.
7. **Check the log** for `Enabling CoinsHomes` and no `ERROR` after it ([Step 2](#step-2-try-it)).
8. **Play:** join, break a few blocks (each one gives 1 coin), run `/coins`, then `/sethome base` and `/home base`. Stop
   the server (`stop`) and start it again: the coins and the home are still there.

The plugin that you build is the one to keep: its code has no demo parts to remove. Packing it for a release is
[at the end of this page](#publishing-your-plugin-optional) and you do not need it to run the plugin.

## Before you start

- **PHP 8.4** for the server: libdb needs it, so the PHP that **starts your server** must be 8.4 or newer.
  [Getting PHP 8.4](#getting-php-84) shows how to check and get it.
- **Composer** on your development computer, to download libdb into the plugin ([Step 0](#step-0-require-libdb-before-and-after-the-first-release)).
- libdb is a [*virion*](glossary.md#virion): a library that is packed inside your plugin's `.phar` file (the single-file
  form of a PocketMine plugin). A plain folder of `.php` files does not contain libdb and cannot load it, so
  [section 5](#5-build-it-and-run-it) packs the folder with a short script.
- The server's PHP already has `pmmpthread`, and `sqlite3` (for SQLite) or `mysqli` (for MySQL) is part of the PocketMine
  binaries.
- Commands are declared in `plugin.yml`, and every command needs a `permission:`: without it the server refuses to load
  the plugin (`Command coins does not have a valid permission set`).

## Getting PHP 8.4

PocketMine-MP starts with the PHP binary that **its own start script** runs (`start.sh` or `start.cmd`), which is often
not the `php` of your shell. With the official binaries that PHP lives in the server's `bin/` folder. Check the one that
matters:

```sh
./bin/php7/bin/php -v     # the path depends on your install: use the php that start.sh runs
```

If it prints 8.4 or newer, go on. If it prints 8.3 or older:

1. **Use the PocketMine PHP 8.4 binary.** The official builds are on the
   [releases page of pmmp/PHP-Binaries](https://github.com/pmmp/PHP-Binaries/releases) (one archive per platform, with
   `pmmpthread` built in). Download the PHP 8.4 archive for your platform, unpack it into the server folder so that it
   replaces the old `bin/` folder, and start the server again. The installer
   (`curl -sL https://get.pmmp.io | bash -s -`) downloads a build together with the server, but which PHP it ships
   differs between releases: read what `php -v` prints, not this page.
2. **Run [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP)** with that binary: it is the server
   libdb is tested on.
3. **On a host** that you do not control: ask the host for a PHP 8.4 runtime, or use a host that offers one.

What you see on an older PHP: libdb declares `"php": "^8.4"`, so the plugin's autoloader refuses to load it with
`Your Composer dependencies require a PHP version ">= 8.4.0". You are running 8.3.6.` The server itself may run fine,
only your plugin fails.

## await-generator in 2 minutes

A database is slow compared to a [tick](glossary.md#tick) (one 50 ms step of the server), so libdb never makes the server
wait for it. You start a query and the answer comes back later. [await-generator](https://github.com/SOF3/await-generator)
lets you write that as normal-looking code.

```php
use SOFe\AwaitGenerator\Await;

Await::f2c(function() : \Generator{
    $user = yield from $repo->findOneBy(["name" => "Steve"]); // the function pauses here
    $this->getLogger()->info("found " . $user?->name);        // and continues here, when the answer is back
});
```

- A function that contains `yield` or `yield from` is a [**generator**](glossary.md#generator). Calling it does not run
  it, it only gives you a `\Generator` object that something has to drive.
- `Await::f2c(fn)` ("function to callback") calls your function, runs it until it needs to wait, and returns at once.
  The rest runs later, on the server thread, when the answer has arrived. Use it where PocketMine calls you:
  `onEnable`, event handlers, commands.
- `yield from <libdb call>` waits for the answer and gives you the result. It is only legal inside such a generator
  function.
- Everything libdb returns that needs the database (`findById()`, `save()`, `transaction()`, ...) is a generator. Its
  docblock says `Generator<..., T>`: `T` is what `yield from` gives you.
- **Errors** are exceptions, thrown at the `yield from`. Put the `try` / `catch` **inside** the generator function,
  around the `yield from`. A `try` around `Await::f2c(...)` does not catch them, because by then the function has
  already returned.
- **If you forget `yield from`** on a query, nothing happens: the query is never sent, and libdb cannot warn you. The
  entity write methods (`persist()`, `add()`, `save()`, `remove()`, `deleteBy()`) are the one exception: they register
  their change when you call them, so without `yield from` the change is still written, you just do not see its
  result or its error. See [Entities](entities.md#when-is-sql-sent).
- Callbacks instead of `yield from` are possible too: [Queries](queries.md#without-await-generator).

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
    description: Show your coins
    permission: coinshomes.use
    usage: /coins
  sethome:
    description: Save your position as a home
    permission: coinshomes.use
    usage: /sethome [name]
  home:
    description: Teleport to a home
    permission: coinshomes.use
    usage: /home [name]
  delhome:
    description: Delete a home
    permission: coinshomes.use
    usage: /delhome [name]
permissions:
  coinshomes.use:
    description: Use the commands of the plugin
    default: true
```

`resources/config.yml`. It must be in `resources/` so that `saveDefaultConfig()` can copy it to the plugin's data folder.
The `database:` section is what you pass to libdb. Every key is described in [Configuration](configuration.md).

`saveDefaultConfig()` copies this file **only when `config.yml` is not there yet**. If you change `resources/config.yml`
and run the plugin again on the same server, nothing changes: edit `plugins/CoinsHomes/config.yml`, or delete it so that
the default is copied again.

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

An [entity](glossary.md#entity) is a class whose public properties are the columns of a table. libdb creates the table
from it, and every object of the class is a row.

```php
<?php

declare(strict_types=1);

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
<?php

declare(strict_types=1);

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

**Why not a list of homes inside `PlayerData`?** A list property is stored as **one** JSON column. The database cannot
search or index inside it, one home cannot be changed or deleted without rewriting the whole list, and two servers that
change two different homes overwrite each other's list. As separate rows, each home is found with an index, changed with
one `UPDATE` and deleted with one `DELETE`. Use a list property for a small value that always travels as a whole, and a
table for things that you count, look up or remove one by one.

**Imports.** `kim\present\libdb\entity\Entity` is the base class, the attributes (`Id`, `TableName`, `Varchar`,
`AutoIncrement`, `UniqueIndex`, ...) are in `kim\present\libdb\entity\attribute`, and `Database` and `DatabaseException`
are in `kim\present\libdb`. [The API reference](reference.md) lists every class with its namespace.

## 3. Main.php: the whole file

Nothing in this file is a demo: it is the plugin to keep. This is the complete `src/coinshomes/Main.php`, with every
`use` line, ready to copy. The parts are explained in section 4.

```php
<?php

declare(strict_types=1);

namespace coinshomes;

use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\block\BlockBreakEvent;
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
        // libdb and await-generator are in the vendor/ folder of the plugin (section 5), which the server does not know
        require_once $this->getFile() . "vendor/autoload.php";
        $this->saveDefaultConfig();
        try{
            $this->db = Database::create($this, $this->getConfig()->get("database"));
        }catch(InvalidArgumentException $e){
            $this->getLogger()->error("Bad database config: " . $e->getMessage());
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }
        // failures that nobody awaits end up here (and in the log): the tick flush, for example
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
        }catch(DatabaseException $e){
            // an EntityFlushException names the entities that were not saved; the database is closed anyway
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
                // left while the row was loading: nothing to keep (a new row is still inserted by the tick flush,
                // which does no harm)
                return;
            }
            $this->players[$uuid] = $data;
        });
    }

    public function onQuit(PlayerQuitEvent $event) : void{
        // This is the "save on quit", and there is nothing to call: forgetting the row is enough, because libdb sends
        // every unsent change with the next tick flush (and close() at shutdown) and frees the object once nothing refers
        // to it
        unset($this->players[$event->getPlayer()->getUniqueId()->toString()]);
    }

    /** The way to earn coins: every block a player breaks gives 1 coin. */
    public function onBlockBreak(BlockBreakEvent $event) : void{
        $data = $this->players[$event->getPlayer()->getUniqueId()->toString()] ?? null;
        if($data !== null){
            $data->coins += 1; // assigning is the whole update: libdb sends it with the next tick flush
        }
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
                    $sender->sendMessage("Your data is still loading, try again in a moment");
                    return true;
                }
                $sender->sendMessage("Coins: " . $data->coins);
                return true;
            case "sethome":
                $this->setHome($sender, $args[0] ?? "home");
                return true;
            case "home":
                $this->goHome($sender, $args[0] ?? "home");
                return true;
            case "delhome":
                $this->deleteHome($sender, $args[0] ?? "home");
                return true;
        }
        return false;
    }

    private function setHome(Player $player, string $name) : void{
        $uuid = $player->getUniqueId()->toString();
        $position = $player->getPosition();
        Await::f2c(function() use ($player, $uuid, $name, $position) : Generator{
            try{
                // the row of this owner and name, or a new one that is inserted by the tick flush
                $home = yield from $this->db->entities(Home::class)->findOrCreate(["owner" => $uuid, "name" => $name]);
                $home->world = $position->getWorld()->getFolderName();
                $home->x = $position->x;
                $home->y = $position->y;
                $home->z = $position->z;
                // write it now and wait, so that "saved" is true: without this the INSERT goes out with the tick flush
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

    private function deleteHome(Player $player, string $name) : void{
        $uuid = $player->getUniqueId()->toString();
        Await::f2c(function() use ($player, $uuid, $name) : Generator{
            try{
                // deletes the rows that match and waits; the number tells whether there was such a home
                $deleted = yield from $this->db->entities(Home::class)->deleteBy(["owner" => $uuid, "name" => $name]);
            }catch(DatabaseException $e){
                $this->getLogger()->error($e->getMessage());
                $player->sendMessage("Could not delete the home");
                return;
            }
            $player->sendMessage($deleted > 0 ? "Home " . $name . " deleted" : "No home called " . $name);
        });
    }
}
```

## 4. What the parts do

One word first: the **tick flush**. A *tick* is one 50 ms step of the server. When you change an entity, libdb does not
send the SQL at that moment: at the start of the next tick it sends everything that changed, in one batch, on a
[worker thread](glossary.md#worker) ([Glossary](glossary.md#tick-flush)). Your code never waits for it, unless you ask
with `save()`.

**Open, create the tables, close** (`onEnable`, `onDisable`)

- `Database::create($this, $config)` takes the **`database:` section** of your config, not the whole config. A missing
  or wrong key throws `InvalidArgumentException` with the name of the key, so the example logs it and disables the
  plugin. `create()` checks only the *shape* of the config. It does not connect, so a wrong host or password is **not**
  reported here: see [Where errors show up](#where-errors-show-up).
- `createTable()` creates the table if it does not exist and checks an existing one ([Schema](schema.md)). It is
  asynchronous: you start it in `onEnable` and **do not have to wait for it**, because finders and writes of that entity
  class wait for it on their own, so a player who joins meanwhile is safe. The `try` / `catch` around it only finds out
  that it failed (a wrong password, an unreachable host, a table that does not match the class), and then the plugin
  disables itself.
- `onError()` receives failures that nobody awaits, such as the [tick flush](glossary.md#tick-flush). They are
  also logged.
- `close()` in `onDisable` writes everything that is unsaved, **also the changes of the players who are still online**,
  waits for running queries and closes the connections. It blocks the server thread until that is done, which is what
  you want at shutdown. In `onDisable`, `$this->db` is not set when the config was rejected, so check it first.
- `config.yml` has keys that you do not need to touch (`worker-limit`, `queue-limit`, `debug-log`): the defaults are
  good, [Configuration](configuration.md) says when to change them.

**Load on join, save on quit** (`onJoin`, `onQuit`)

- `findOrCreate(["uuid" => $uuid])` gives the stored row, or a **new** `PlayerData` with that uuid that is inserted by
  the tick flush. `onJoin` keeps the row in `$players`.
- The join handler is a generator, so the player may have left by the time the row is loaded: check `isConnected()`.
- **`onQuit` is one line, and that line is the "save on quit".** There is nothing to call: it forgets the row (`unset`),
  and the change of the last second is **not** lost, because libdb keeps every unsent change and writes it with the next
  tick flush (and `close()` writes it at shutdown). So the data of a player who leaves is saved within one tick. Once
  nothing refers to the object, PHP frees it, because libdb holds loaded entities only through
  [weak references](glossary.md#weak-reference). You do not call `save()` and you do not free anything yourself.
- *Optional: free the memory at once.* If you want the object gone right when the player leaves (a server with very
  many short visits), save and then [`evict()`](glossary.md#evict) it. `evict()` refuses (throws `LogicException`) when
  something is still unsent, which is why `save()` comes first, and it returns `false` when the player has rejoined and
  the object is in use again. The `catch` covers the two cases that can still throw (the server is stopping, or another
  plugin changed the object):

  ```php
  // add these two lines to the `use` lines at the top of Main.php:
  use kim\present\libdb\DatabaseClosedException;
  use LogicException;

  // and replace onQuit with:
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
              yield from $repo->save($data); // write it first: evict() refuses an object with unsent changes
          }catch(DatabaseException $e){
              $this->getLogger()->error("Cannot save the data of " . $uuid . ": " . $e->getMessage());
              return;
          }
          if(!isset($this->players[$uuid])){ // the player did not rejoin meanwhile
              try{
                  $repo->evict($data);
              }catch(LogicException | DatabaseClosedException){
                  // harmless: the garbage collector frees the object later
              }
          }
      });
  }
  ```

  The plugin does not use it: nothing breaks without it.

**Earning coins** (`onBlockBreak`)

- `$data->coins += 1;` is the whole "update". Assigning to a property of a loaded entity marks it changed, and libdb sends
  one `UPDATE` with the changed columns with the next tick flush, together with every other change that waits for it. Breaking
  a block 100 times in one tick is one statement. A handler skips events that another plugin cancelled.
- The change is not awaited: losing the last second of a coin reward in a crash does not matter. For data that the player
  must be able to rely on, wait for the write, as `setHome` does below.

**Changing coins from a command** (a snippet, not in the plugin)

The same `+=` works from any command. This is the function behind a command such as `/givecoins <player> <amount>`; it
works for a player who is online and for one who is not, and it waits for the write so that the message you send
afterwards is true (`PlayerRow` there is the `PlayerData` of this page: a `uuid` and `coins`):

```php
/**
 * What a command such as `/givecoins <player> <amount>` does with the row of a player, online or not: change the
 * property, then wait until it is written, so that the message that follows is true.
 *
 * @param EntityRepository<PlayerRow> $repo
 *
 * @return Generator<mixed, mixed, mixed, int> the new balance
 */
public static function give(EntityRepository $repo, string $uuid, int $amount) : Generator{
    $data = yield from $repo->findOrCreate(["uuid" => $uuid]); // the object that is loaded already, if there is one
    $data->coins += $amount;                                   // the whole update
    yield from $repo->save($data);                             // send it now and wait for it
    return $data->coins;
}
```

Call it like `setHome` does: inside `Await::f2c(function() : Generator{ try{ $coins = yield from GiveCoins::give(...); }catch(DatabaseException $e){ ... } })`.
If the player is online, `findOrCreate` returns the very object that `$players` holds, so the cached balance is updated
as well. A transfer between two players (`/pay`) must not be two separate saves: use a
[transaction](transactions.md), where it is explained with coins.

**Why coins are cached and homes are queried**

A command answers at once, it cannot wait for the database. `/coins` is used all the time, so the row of every online
player is **kept in memory**: loaded on join, kept in the `$players` map, and read without a query (the loaded entity *is*
the cache, thanks to the [identity map](glossary.md#identity-map)). A home is used rarely, so `/home`, `/sethome` and
`/delhome` simply **query** each time and answer when the database does. You could cache homes too, but then you have to
keep the cache right when a home is added or removed; for rare data a query is simpler. A command that runs before the
coins are loaded says "still loading, try again in a moment": that lasts one query, milliseconds on SQLite.

**Commands and homes** (`onCommand`, `setHome`, `goHome`, `deleteHome`)

- `onCommand()` is called by PocketMine for every command that `plugin.yml` declares under `commands:`. Return `true`
  when you handled it (`false` makes PocketMine print the `usage:` text).
- A home is found or created by `["owner" => $uuid, "name" => $name]`. Assigning the position afterwards works for a
  found row and for a new, queued row alike. The world is stored by its **folder name** (`getFolderName()`), and
  `getWorldByName()` of PocketMine looks a world up by the same name, so the two match.
- `setHome` ends with `yield from ...->save($home)` and sends "Home saved" only after it. Without the `save()` the
  message would come first and the INSERT with the tick flush, so a crash in between would lose a home the player
  was told about.
- `/delhome` is `deleteBy(["owner" => $uuid, "name" => $name])`: it deletes the rows that match, waits until the
  database has done it and returns how many there were, so `0` means "no such home". To delete an object that you
  already hold, use `yield from $repo->remove($home)`.

### Where errors show up

| What is wrong | Where you see it | What the log shows |
|---------------|------------------|--------------------|
| The config section is not valid: a missing `schema`, an empty host, a port out of range, a numeric password written bare, the whole config passed instead of `database:` | at once, as an `InvalidArgumentException` from `Database::create()` | your own `catch` line: `Bad database config: mysql.password is a number, ...` |
| A key that libdb does not know (a typo such as `usernme`) | `create()` works and logs a warning | `libdb: unknown key "mysql.usernme" in the database config is ignored, check the spelling` |
| **Wrong password**, unknown schema, an account without the right to connect from this host | **not** in `create()`. The worker thread connects when it gets its first query, so the first query fails: here the `createTable()` of `onEnable` | `Cannot create the tables: Failed to connect to MySQL: Access denied for user 'libdb'@'10.0.0.5' (using password: YES)`. The message of the server follows `Failed to connect to MySQL:`; the error code of the `SqlException` is the MySQL one (1045, 1044, 1049) |
| **Host that cannot be reached** (down, wrong name or port, firewall) | the same: the first query, not `create()`. A refused connection fails at once; a firewall that drops packets fails after `connect-timeout` (5 seconds by default) | the same line with the reason of the system, for example `Failed to connect to MySQL: Connection refused`. The error code is 2002 or 2003 and the exception is *transient*: [Errors](errors.md#error-codes-at-a-glance) |
| A table that does not match the entity class | `createTable()` | `SchemaMismatchException`, a `DatabaseException`: [Schema](schema.md) |
| SQLite: a file that cannot be opened (for example a folder that is not writable) | the first query, as a `SqlException` | `Cannot create the tables: Failed to open SQLite database "...": ...` with the reason of SQLite |

The connection is opened by the worker thread, **not** by `create()`, and each query of a failed connection fails again
with the same message until the database is reachable: libdb tries again with the next query. The `catch` around
`createTable()` turns the first such failure into a log line and disables the plugin, so a server that cannot reach MySQL
does not run half-way. A failure that nobody awaits goes to `onError()` and to the log. A message often ends with
`[SQL: ...]`, the beginning of the statement that was running when the connection failed.

**What `onDisable` should do.** Call `$this->db->close()` once, inside a `try`, and catch `DatabaseException`, as the
example does. `close()` throws `EntityFlushException` when something could not be saved (a rejected row, a database that
went away while the server stops). The message names the entities and the database is closed anyway: log it and carry
on, there is nothing to retry. A second `close()` does nothing. Details: [Errors](errors.md#shutdown).

**Three common mistakes**

| Mistake | What you see |
|---------|--------------|
| `try` around `Await::f2c(...)` instead of inside the function | the exception is not caught, the server logs `SOFe\AwaitGenerator\AwaitException: Unhandled async exception: <the message of your exception>` |
| calling a libdb method without `yield from` | nothing, the query is never sent (the entity write methods are the exception, see above) |
| passing the whole config to `Database::create()` | `InvalidArgumentException: database section is missing or is not a map of settings` |

### Snippet: list the homes

Not in the plugin, so that the plugin stays small. Add `homes` to `plugin.yml` and a `case "homes":` that calls this
method. `findBy()` reads many rows and `orderBy:` sorts them:

```php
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
```

<a id="6-run-it-on-a-server"></a>

## 5. Build it and run it

The folder of section 1 is source code, not yet a plugin that can run: **libdb and await-generator are not in it**, and
PocketMine only knows the classes of the plugin itself. Without them the server stops at the first use of `Database`
with `Class "kim\present\libdb\Database" not found`. This section downloads them (Step 0), packs everything into one
`.phar` file (Step 1) and starts it (Step 2).

### Step 0: require libdb (before and after the first release)

Create `composer.json` in the plugin folder. **There is no tagged libdb release yet** (see
[Stability](stability.md#versions)), so `"~0.1.0"` finds nothing until `0.1.0` is tagged: Composer answers
`Could not find a matching version of package presentkim/libdb`. Until then require the development branch:

```json
{
  "name": "yourname/coinshomes",
  "require": {
    "presentkim/libdb": "dev-main"
  },
  "replace": {
    "pocketmine/pocketmine-mp": "*"
  }
}
```

- `dev-main` is the `main` branch of the repository. If your Composer version still complains about stability, add
  `"minimum-stability": "dev"` and `"prefer-stable": true` to the same file.
- **When `0.1.0` is tagged,** change `"dev-main"` to `"~0.1.0"` (patch releases only, see
  [Stability](stability.md#versions)), delete `minimum-stability` if you added it, and run
  `composer update presentkim/libdb`. A plugin that you publish should depend on a tag, not on `dev-main`.
- `replace` tells Composer that the server provides PocketMine-MP (libdb lists it as a requirement), so Composer does not
  download PocketMine into your plugin. A side effect: your editor will not know the PocketMine classes. For
  autocomplete, add `pocketmine/pocketmine-mp` (or `axolotl-pm/pocketmine-mp`) under `require-dev` in a separate copy of
  this file, or ignore the editor's warnings: the server has the classes.

Then run `composer install --no-dev` in the plugin folder. It creates `vendor/` with libdb and `sof3/await-generator`.

Composer may print `Failed to download sof3/await-generator from dist: ... Now trying to download from source`. That is
harmless: the download from the fast archive failed (a GitHub rate limit or login prompt), Composer used `git` instead
and went on. It is only a problem if the command ends with an error and no `vendor/` folder.

**If your development computer has PHP below 8.4.** Composer checks the PHP of the machine where you run it, not the PHP
of your server. A typical beginner has PHP 8.3 on the laptop and 8.4 binaries on the server, and then Composer stops with
`presentkim/libdb dev-main requires php ^8.4`. Tell Composer to skip that one check, and the check for extensions that
your laptop may lack (`ext-sqlite3`, `ext-mysqli`, `ext-pmmpthread`: the server has them):

```sh
composer install --no-dev --ignore-platform-req=php --ignore-platform-req='ext-*'
```

The flags only silence the check on your machine: **the server must still run PHP 8.4**.

### Step 1: build the phar

PocketMine-MP loads a plugin from a `.phar` file. The short script `build.php` packs the folder (it needs `plugin.yml` and
`vendor/` in it) and checks the result. Save it **next to** the plugin folder, not inside it, and write the phar there
too: the script packs everything in the folder, so a phar inside it would be packed into itself.

```php
<?php

declare(strict_types=1);

// Packs a plugin folder (plugin.yml, resources/, src/ and vendor/) into a .phar that PocketMine-MP can load.
// Usage: php -d phar.readonly=0 build.php <plugin folder> <output.phar>
$folder = $argv[1] ?? "";
$output = $argv[2] ?? "";
if($folder === "" || !str_ends_with($output, ".phar")){
    fwrite(STDERR, "Usage: php -d phar.readonly=0 build.php <plugin folder> <output.phar>\n");
    exit(1);
}
$root = realpath($folder);
if($root === false || !is_file($root . "/plugin.yml")){
    fwrite(STDERR, "There is no plugin.yml in " . $folder . "\n");
    exit(1);
}
if(is_file($output)){
    unlink($output);
}
$phar = new Phar($output);
$phar->startBuffering();
$phar->buildFromDirectory($root);
$phar->stopBuffering();
echo $output . ": " . count($phar) . " files, plugin.yml and vendor/autoload.php included: "
    . (isset($phar["plugin.yml"]) && isset($phar["vendor/autoload.php"]) ? "yes" : "no") . "\n";
```

Then run:

```sh
php -d phar.readonly=0 build.php CoinsHomes CoinsHomes.phar
```

You should see a line such as `CoinsHomes.phar: 1234 files, plugin.yml and vendor/autoload.php included: yes`. Without
`-d phar.readonly=0` PHP stops with `creating archive "CoinsHomes.phar" disabled by the php.ini setting phar.readonly`.
Extra files in the phar (`composer.json`, `composer.lock`, and libdb's own `docs/` and `tools/` folders) are harmless: the
phar is only larger than it has to be (the shaded build below is the tidy way). After every change of the plugin, build again
and replace the phar in `plugins/`.

**Why `Main.php` starts with `require_once ... "vendor/autoload.php"`:** the server only knows the classes in `src/` of
the plugin, so this line makes libdb and await-generator visible. `getFile()` is the path of the plugin, `phar://.../CoinsHomes.phar/`
when it is a phar. Keep the line in every build. The [worker threads](glossary.md#worker) that run the queries need no
code from you: libdb finds the same autoloader for them.

### Step 2: try it

1. Copy `CoinsHomes.phar` to the server's `plugins/` folder, start the server and read the log. You want a line
   `Enabling CoinsHomes` and no `ERROR` after it; libdb then creates `plugin_data/CoinsHomes/data.sqlite`.
   If the log says `Class "kim\present\libdb\Database" not found`, the libraries are not inside the plugin: the build left
   out `vendor/`.
2. Join and run `/coins`: `Coins: 0`, a new player starts with 0. Break a few blocks and run it again: one coin per
   block. Then `/sethome base` answers `Home base saved`, `/home base` teleports you back, and `/delhome base` followed
   by `/home base` answers `No home called base`.
3. Stop the server (`stop`, not a crash) and start it again. `/coins` and `/home base` still work: the data survived the
   restart.

With `type: mysql` the same code runs against a MySQL server. Nothing else changes. If the log shows `Cannot create the
tables: Failed to connect to MySQL: ...`, see [Where errors show up](#where-errors-show-up).

**That is the end of the beginner path.** Everything below is optional.

## Publishing your plugin (optional)

You need this only to **publish** a plugin to other servers. For your own server the phar of Step 1 is enough. Do not
publish that phar: two plugins that bundle different versions of the same library would clash. A release
[shades](glossary.md#shading) the libraries: it renames their namespaces inside your phar.

### B. A release (shaded phar)

1. **Easiest: start from the [plugin template](https://github.com/presentkim-pm/plugin-template).** Put the files of
   section 1 into its `src/` and `resources/`, require libdb as in Step 0, and let its release workflow build the phar:
   it packs the Composer libraries and shades their namespaces for you (see [the README](../README.md#install)).
2. **Without the template,** shade with [php-scoper](https://github.com/humbug/php-scoper). The idea: copy the plugin
   to a build folder, `composer install --no-dev` there, let php-scoper rewrite `src/` **and** `vendor/` so that
   `kim\present\libdb` and `SOFe\AwaitGenerator` become `coinshomes\libs\kim\present\libdb` and so on, regenerate the
   autoloader, then pack with the same `build.php`. Two things must stay unshaded: `pocketmine\*` and `pmmp\*` (the
   server), and your own namespace (`coinshomes`), so that `main:` in `plugin.yml` still matches.

   `scoper.inc.php` (below), saved next to the plugin folder, then the commands (add the `--ignore-platform-req` flags
   of Step 0 to `composer install` if you needed them there):

   ```sh
   rm -rf build && mkdir build
   cp -r plugin.yml resources src composer.json composer.lock scoper.inc.php build/
   composer install --no-dev --working-dir=build
   cd build
   php-scoper add-prefix --output-dir=../scoped --force      # reads scoper.inc.php of the current folder
   cd ..
   composer dump-autoload --working-dir=scoped --classmap-authoritative --no-dev
   php -d phar.readonly=0 build.php scoped CoinsHomes.phar
   ```

   - `composer.lock` exists because Step 0 ran `composer install` (the `cp` fails without it).
   - `php-scoper` here means `php php-scoper.phar` (or the binary you installed).
   - If the log says `Class "..." not found`, a namespace was missed in `exclude-namespaces`.
   - Check the phar before you ship it: `vendor/composer/autoload_classmap.php` in it must list the prefixed names, for
     example `coinshomes\libs\kim\present\libdb\Database`.

```php
<?php

declare(strict_types=1);

// Settings for humbug/php-scoper (see docs/getting-started.md, "B. A release"): the libraries move into the
// namespace "coinshomes\libs", the server's own classes and the plugin itself stay where they are.
return [
    "prefix" => "coinshomes\\libs",
    "exclude-namespaces" => ["pocketmine", "pmmp", "coinshomes"]
];
```

### Optional: load a plugin folder with the DevTools plugin

You do not need this: `build.php` is the default way. DevTools lets PocketMine-MP load a plugin from a plain folder, and
its `/makeplugin` command packs a loaded plugin folder into a phar. It is itself a plugin that you install:

1. Get `DevTools.phar` for your server version from the DevTools project of PocketMine-MP (`pmmp/DevTools` on GitHub;
   look there for its release downloads). Or build it from the server's source: clone the server repository **with
   submodules** (`git clone --recursive https://github.com/axolotl-pm/PocketMine-MP`), run `composer install`, then
   `composer make-devtools`. The phar appears in the `plugins/` folder of that checkout.
2. Copy `DevTools.phar` into your server's `plugins/` folder and restart the server. The log then lists `DevTools`.
3. Put the plugin folder (**with `vendor/` inside**, from Step 0) into `plugins/`, or run `/makeplugin CoinsHomes` and use
   the phar that the command reports. Its own README has the exact output folder.

### Optional: disable, enable and reload

PocketMine-MP has no supported `/reload`: restart the server to change a plugin. If a plugin manager disables and enables
your plugin again, the code of this page already does the right thing: `onDisable()` calls `close()` and `onEnable()` calls
`Database::create()` again, which starts new worker threads, and libdb keeps no static state from the first database.
Do not keep entities or repositories across it. Details: [Errors: Lifecycle](errors.md#lifecycle-disable-enable-and-reload).

## What to remember

| Do | Do not |
|----|--------|
| `try` / `catch (DatabaseException $e)` inside every generator that you start with `Await::f2c` | Put the `try` around `Await::f2c(...)` |
| `yield from` every libdb call that returns a `Generator` | Call it and drop the result |
| Pass the `database:` section to `Database::create()` | Pass the whole config, or `null` |
| Quote a numeric MySQL password in YAML (`password: "1234"`) | Write it bare, it is rejected |
| Wrap `close()` in `try` / `catch (DatabaseException $e)` | Let `onDisable` fail on a flush error |
| Use `$tx`, not `$db`, inside `$db->transaction(...)` | Mix them, it throws `LogicException` |

## Next

- Everything about the config keys: [Configuration](configuration.md)
- Properties, attributes, types and what is sent when: [Entities](entities.md)
- Joins, aggregates and raw SQL: [Queries](queries.md)
- What libdb promises about entity writes: [Guarantees](entities.md#guarantees)
- How fast it is and how to size it: [Performance](performance.md)
- Every public method: [API reference](reference.md)
- Words you may not know yet: [Glossary](glossary.md)
- Upgrading libdb later: [Upgrading libdb](stability.md#upgrading-libdb)
- All pages and who each is for: [Documentation index](README.md)

## For contributors

You never need this to follow the page. The files of this page are real files of the repository, in
[`tests/docs`](https://github.com/presentkim-pm/libdb/tree/main/tests/docs): `coinshomes` is this plugin, `packaging`
holds `build.php` and `scoper.inc.php`. PHPStan analyses them, `DocsExamplesTest` checks that this page shows them
exactly as they are, and the CI job "Real server (PocketMine)" (`tests/server/run.sh docs`) builds the plugin with the
shaded commands of section B and starts it on a real server, see
[Compatibility](compatibility.md#what-the-real-server-job-runs). The commands of Steps 0 to 2 and of B are therefore run
by CI, except the DevTools route, which is not checked against a running DevTools.
