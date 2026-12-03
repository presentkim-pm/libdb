# Getting started

**What you will learn:** how to build a complete plugin with libdb: a per-player coin balance and a list of homes. You
will load data on join, save it on quit, handle errors and close the database on shutdown. The page also explains
`await-generator`, which libdb uses for every query.

This page uses one example plugin, "CoinsHomes", everywhere in the docs. Every file is shown whole on this page, so you
do not need the repository: copy the files from here. If you want something smaller first, try the
[quick start in the README](../README.md#-quick-start): one entity and one listener. Words that you may not know (*tick*,
*flush*, *batch*, *managed*, *identity map*) are explained in the [Glossary](glossary.md). All pages are listed in the
[documentation index](README.md).

## Contents

- [Fast path: from nothing to a running plugin](#fast-path-from-nothing-to-a-running-plugin)
- [Before you start](#before-you-start) and [Getting PHP 8.4](#getting-php-84)
- [await-generator in 2 minutes](#await-generator-in-2-minutes)
- [1. The files](#1-the-files), [2. The entities](#2-the-entities), [3. Main.php: the whole file](#3-mainphp-the-whole-file)
- [4. What the parts do](#4-what-the-parts-do), including [where errors show up](#where-errors-show-up)
- [5. Three common mistakes](#5-three-common-mistakes)
- [6. Run it on a server](#6-run-it-on-a-server): [Step 0: require libdb](#step-0-require-libdb-before-and-after-the-first-release),
  [A. A quick test phar](#a-a-quick-test-on-your-own-server-no-shading), [Try it](#try-it),
  then the optional parts: [B. A release (shaded phar)](#b-a-release-shaded-phar) and
  [DevTools](#optional-load-a-plugin-folder-with-the-devtools-plugin)
- [What to remember](#what-to-remember), [Next](#next) and [For contributors](#for-contributors)

## Fast path: from nothing to a running plugin

If you only want to see CoinsHomes run, do these eight steps. Every step says where the details are; read them only when
a step does not work.

1. **Get PHP 8.4 for the server.** Run the PHP that starts your server with `-v`; it must print 8.4 or newer
   ([Getting PHP 8.4](#getting-php-84)). Your development machine needs PHP and
   [Composer](https://getcomposer.org/) too, but its PHP version does not matter much (see step 3).
2. **Create the plugin folder `CoinsHomes/`** and put in it the files of [section 1](#1-the-files),
   [section 2](#2-the-entities) and [section 3](#3-mainphp-the-whole-file) (`plugin.yml`, `resources/config.yml` and the
   three PHP files in `src/coinshomes/`), and the `composer.json` of [Step 0](#step-0-require-libdb-before-and-after-the-first-release).
3. **Install the libraries:** in the folder `CoinsHomes/` run `composer install --no-dev`. If it says that libdb
   `requires php ^8.4`, your *development* PHP is older than the server's: add `--ignore-platform-req=php`
   ([Step 0](#step-0-require-libdb-before-and-after-the-first-release)).
4. **Save `build.php`** from [A. A quick test](#a-a-quick-test-on-your-own-server-no-shading) next to the folder
   `CoinsHomes/` (not inside it).
5. **Build the phar:** `php -d phar.readonly=0 build.php CoinsHomes CoinsHomes.phar`. It prints a line ending in
   `included: yes`.
6. **Drop `CoinsHomes.phar` into the `plugins/` folder** of the server and start the server.
7. **Check the log** for `Enabling CoinsHomes`, and no `ERROR` or `Class ... not found` after it ([Try it](#try-it)).
8. **Play:** join, run `/sethome base` and `/home base`, stop the server (`stop`) and start it again: the home is still
   there. `/coins` shows `Coins: 0`: this plugin has no way to earn coins, your own game logic does that
   ([Changing the coins](#snippets-that-are-not-in-the-plugin)).

The plugin that you build is the one to keep: its code has no demo parts to remove. The shading for a release (B) and the
DevTools plugin are explained **after** you have it running.

## Before you start

- **PHP 8.4.** libdb needs it, so the PHP that **starts your server** must be 8.4. See
  [Getting PHP 8.4](#getting-php-84) below: it is the first thing to check.
- PHP extensions: `sqlite3` for SQLite, `mysqli` for MySQL. The server's own build already has `pmmpthread`.
- libdb is a *virion*: a library that is packed into your plugin's phar. A plugin that is only a folder of `.php`
  files does **not** contain libdb and cannot load it. [Section 6](#6-run-it-on-a-server) shows how to get it in, for a
  quick test (a short `build.php` script) and for a release. The easiest way for a release is the
  [plugin template](https://github.com/presentkim-pm/plugin-template), which does the packing for you.
- **Composer** on your development machine, to download libdb into the plugin ([section 6](#6-run-it-on-a-server)).
  libdb has no release yet, so [section 6](#6-run-it-on-a-server) also says how to require it before `0.1.0` exists.
- Commands that a plugin handles are declared in `plugin.yml`. PocketMine calls `PluginBase::onCommand()` for the ones
  that are declared there, and the method returns `true` when it handled the command (see the file below). Every
  command needs a `permission:`; without it the server refuses to load the plugin (`Command coins does not have a valid
  permission set`).

## Getting PHP 8.4

PocketMine-MP starts with the PHP binary that **its own start script** runs (`start.sh` or `start.cmd`), which is often
not the `php` of your shell. With the official PocketMine-MP binaries that PHP lives in the server's `bin/` folder.
Check the one that matters, and do not trust `php -v` of another PHP:

```sh
./bin/php7/bin/php -v     # the path depends on your install: use the php that start.sh runs
```

If it prints 8.4 or newer, go on. If it prints 8.3 or older:

1. **Use PHP 8.4 binaries for PocketMine-MP.** The official PHP builds of the PocketMine-MP project are published on the
   [releases page of pmmp/PHP-Binaries](https://github.com/pmmp/PHP-Binaries/releases) (one archive per platform, with
   `pmmpthread` and the other extensions built in). Download the PHP 8.4 archive for your platform, unpack it into the
   server folder so that it replaces the old `bin/` folder, and start the server again. The official installer
   (`curl -sL https://get.pmmp.io | bash -s -`) downloads such a build together with the server. Which PHP version a
   given PocketMine-MP release is built with differs between releases, and libdb's CI does not run on stock PocketMine-MP
   ([Compatibility](compatibility.md)), so read the version your `php -v` prints, not this page.
2. **Or run [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP)**, the server that libdb is tested
   on, with a PHP 8.4 build.
3. **On a host** that you do not control: ask the host for a PHP 8.4 runtime for the server, or use a host that offers one.

What you see on an older PHP: libdb declares `"php": "^8.4"`, so the Composer autoloader of your plugin refuses to load
it and the plugin does not start. The message comes from Composer's platform check and ends with the PHP version that
you run:

```
Composer detected issues in your platform: Your Composer dependencies require a PHP version ">= 8.4.0". You are running 8.3.6.
```

(It is thrown as a `RuntimeException` the first time `vendor/autoload.php` is loaded. If you built the phar with
Composer's platform check switched off, there is no such friendly message: use the PHP version check above instead.)
This does not stop PocketMine-MP itself: the server may run fine on that older PHP, only your plugin fails.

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
  PocketMine calls you: `onEnable`, event handlers, commands. It returns an `Await` object that the examples ignore:
  you do not need it, the function runs whether you keep it or not.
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

`resources/config.yml`. It must be in `resources/` so that `saveDefaultConfig()` can copy it to the data folder. The
`database:` section is what you pass to libdb. Every key is described in [Configuration](configuration.md).

`saveDefaultConfig()` copies this file to the plugin's data folder **only when `config.yml` is not there yet**. It never
overwrites an existing one. So if you change `resources/config.yml` and run the plugin again on the same server, nothing
changes: edit `plugins/CoinsHomes/config.yml` (or delete it, so that the default is copied again).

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
search, sort or index inside it, a single home cannot be added, changed or deleted without rewriting the whole list,
and two servers that change two different homes overwrite each other's list. As separate rows, each home is a row that
you find with an index, change with one `UPDATE` and delete with one `DELETE`. Use a list property for a small value
that always travels as a whole (a few settings), and a table for things that you count, look up or remove one by one.

**Imports.** If your IDE does not complete them: `kim\present\libdb\entity\Entity` is the base class, the attributes
(`Id`, `TableName`, `Varchar`, `AutoIncrement`, `UniqueIndex`, ...) are in `kim\present\libdb\entity\attribute`, and
`Database` and `DatabaseException` are in `kim\present\libdb`. [The API reference](reference.md) lists every class with
its namespace.

## 3. Main.php: the whole file

Nothing in this file is a demo: it is the plugin to keep, and a release needs no cleaning up. This is the complete
`src/coinshomes/Main.php`, with every `use` line, ready to copy. The parts are explained below it.
The namespaces to remember: the database, the config and `DatabaseException` are in `kim\present\libdb`, entities in
`kim\present\libdb\entity`.

```php
<?php

declare(strict_types=1);

namespace coinshomes;

use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseException;
use LogicException;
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
        // libdb and await-generator are in the vendor/ folder of the plugin (section 6), which the server does not know
        require_once $this->getFile() . "vendor/autoload.php";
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
                // left while the row was loading: nothing to free. Entities are held weakly, so the object is garbage
                // collected (a new row is still inserted at the end of the tick, which does no harm)
                return;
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
                try{
                    $repo->evict($data);
                }catch(LogicException | DatabaseClosedException){
                    // evict() throws when the object changed again after the save (a LogicException) or when the
                    // database was closed meanwhile. Both are harmless here: the object is freed by the garbage collector
                }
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

**Open, create the tables, close** (`onEnable`, `onDisable`)

- `Database::create($this, $config)` takes the **`database:` section** of your config, not the whole config. A missing
  or wrong key throws `InvalidArgumentException` with the name of the key, so catch it, log it and disable the plugin.
  The message is plain: for example `database section is missing or is not a map of settings` when you passed the whole
  config, or `mysql.password is a number, put it in quotes so that YAML keeps it as written (password: "1234")`.
  `create()` checks only the *shape* of the config. It does not connect, so a wrong host or password is **not** reported
  here: see [Where errors show up](#where-errors-show-up).
- `createTable()` is asynchronous. It creates the table if it does not exist and checks an existing one
  ([Schema](schema.md)). You start it in `onEnable` and **do not have to wait for it**: finders and writes of that
  entity class wait for its `createTable()` on their own, so a player who joins while the table is still being created
  just waits a few milliseconds. The `try` / `catch` around it is only there to find out that it failed (a wrong
  password, a host that cannot be reached, a table that does not match the class), and then the plugin disables itself.
- In `onDisable`, `$this->db` is not set when the config was rejected, so check it first.
- `config.yml` has keys that you do not need to touch. `worker-limit` (MySQL connections), `queue-limit` and `debug-log`
  are tuning knobs with good defaults, and this tutorial leaves them out; [Configuration](configuration.md) says when to
  change them (almost never).
- `onError()` receives failures that nobody awaits, such as a flush at the end of a tick. They are also logged.
- `close()` in `onDisable` writes everything that is unsaved, **also the pending changes of the players who are still
  online**, waits for running queries and closes the connections. So the shutdown needs no extra save loop; the quit
  handler below is only about freeing memory and about not losing data while the server keeps running.
  **`close()` blocks the server thread** until that is done, with no time limit of its own (the MySQL `read-timeout`
  and `connect-timeout` bound each statement, see [the worst case](errors.md#how-long-can-shutdown-take)). What `onDisable`
  should do about its exceptions is in [Where errors show up](#where-errors-show-up).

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
with the same message until the database is reachable: libdb does not give up, it tries again with the next query. The
`catch` around `createTable()` in the example turns the first such failure into a log line and disables the plugin, so a
server that cannot reach MySQL does not run half-way. In a plugin that should keep running without its database, log
the error and leave the plugin enabled: later queries try the connection again. A failure that nobody awaits, such as the
flush of new rows at the end of a tick, goes to `onError()` and to the log, so a misconfigured server is not silent. A message often ends with
`[SQL: ...]`, the beginning of the statement that was running when the connection failed.

**What `onDisable` should do.** Call `$this->db->close()` once, inside a `try`, and catch `DatabaseException`, as the
example does:

- `close()` throws `EntityFlushException` when something could not be saved (a rejected row, a database that went away
  while the server stops). The message names the entities, and the database is closed anyway: log it and carry on.
  There is nothing to retry, the server is stopping.
- `close()` itself never throws `DatabaseClosedException`: a second `close()` does nothing. That exception is what
  every *other* call throws once the database is closed: a command or a quit handler that runs while the server stops,
  or a transaction that was still waiting for a connection. It is a `DatabaseException` too, so the same `catch` is
  enough, and the handlers of the example catch it where it can happen (`onQuit`).
- The flush inside `close()` rethrows the failure that stopped it, so in principle it can be another subclass of
  `DatabaseException`. One `catch (DatabaseException $e)` covers all of them, see [Errors](errors.md#shutdown).
- Do not let anything else in `onDisable` depend on `close()` succeeding: put the log line first, then the rest.

**Load on join, save on quit** (`onJoin`, `onQuit`)

- `findOrCreate(["uuid" => $uuid])` gives the stored row, or a **new** `PlayerData` with that uuid that is inserted at
  the end of the tick. The optional second argument is a function that sets properties of a *new* row only.
- The join handler is a generator, so the player may have left by the time the row is loaded: check `isConnected()`.
  If the player has left, the handler returns without keeping or evicting anything, and that is harmless: nothing but
  the identity map refers to the loaded object, and the identity map holds entities **weakly**, so the object is garbage
  collected. A row that `findOrCreate()` had to create is still inserted at the end of the tick, with 0 coins. If you
  prefer to free the object at once, call `$repo->evict($data)` there.
- On quit: libdb already saves changes at the end of every tick. `save()` is there so that the write has reached the
  database *before* `evict()`. `evict()` forgets the object to free memory and refuses (throws `LogicException`) if
  it still has an unsent change.
- `evict()` returns `false` when a finder handed the object out again in the meantime: the player rejoined while the
  quit was saving. Then the object stays in use, so it must not be dropped.
- **Can `evict()` throw in `onQuit`?** In theory yes, in two cases, and the example catches both. It throws a
  `LogicException` when the object has an unsent change or a write in flight, and a `DatabaseClosedException` when the
  database was closed. After `yield from $repo->save($data)` neither should happen: the continuation runs right after the
  save finished, with no other server code in between, and `$data` was already removed from `$players`, so no command can
  change it. They can still happen when the server is stopping (`close()` runs while the quit is saved) or when
  another plugin holds the object. The `catch` makes the handler safe without hiding anything that matters: an object that
  is not evicted is simply freed by the garbage collector later.
- If you never evict, nothing breaks: entities are held weakly, so an object that nobody references is garbage
  collected, and the next `findOrCreate` loads it again.

**Why coins are cached and homes are queried**

A command answers at once, it cannot wait for the database. `/coins` is used all the time, so the row of every online
player is **kept in memory**: loaded on join, kept in the `$players` map (the loaded entity *is* the cache, thanks to the
[identity map](glossary.md)), and read without a query. A home is used rarely (a few times per session),
so `/home`, `/sethome` and `/delhome` simply **query** each time, and answer when the database does. You could cache homes
too, but then you have to keep the cache right when a home is added or removed; for rare data a query is simpler.
A command that runs before the coins are loaded says "still loading, try again in a moment". That lasts as long as one
query takes (milliseconds on SQLite, a network round trip on MySQL), so a player who types the command by hand will
almost never see it; if you want to be sure, send the message from your own code a moment after the row is loaded.

**Commands and homes** (`onCommand`, `setHome`, `goHome`, `deleteHome`)

- `$data->coins += 5;` is the whole "update". Assigning to a property of a stored entity marks it
  changed. libdb sends one `UPDATE` with the changed columns at the end of the tick, together with every other change
  of that tick. The plugin has no command that changes the coins: your own game logic does, see
  [the snippets below](#snippets-that-are-not-in-the-plugin).
- A home is found or created by `["owner" => $uuid, "name" => $name]`. Assigning the position afterwards works for a
  found row and for a new, queued row alike. The world is stored by its **folder name** (`getFolderName()`), and
  `getWorldByName()` of PocketMine looks a world up by the same folder name, so the two match: that is not a bug.
- `setHome` ends with `yield from ...->save($home)` and sends "Home saved" only after it. Without the `save()` the
  message would come first and the INSERT would follow at the end of the tick, so a crash in between would lose a
  home the player was told about. Use this for anything the player must be able to rely on; for a change that does not
  matter if the last second is lost (a coin reward), leave it to the end-of-tick batch.
- `/delhome` is `deleteBy(["owner" => $uuid, "name" => $name])`: it deletes the rows that match, waits until the
  database has done it and returns how many there were, so `0` means "no such home". To delete an object that you
  already hold, use `yield from $repo->remove($home)`. A home that was loaded and is deleted by `deleteBy()` is
  detached: you can still read it, but not change it.
- `onCommand()` is called by PocketMine for every command that `plugin.yml` declares under `commands:`. Return `true`
  when you handled it (a `false` makes PocketMine print the `usage:` text). A command that is not in `plugin.yml` is
  never delivered to it.

### Snippets that are not in the plugin

Two things that the plugin leaves out, so that it is ready to publish as it is. Both are short and not tested like
the files above; they use the names of the plugin.

*Changing the coins.* Do it from your own game code, on the row that `onJoin` loaded into `$players`:

```php
$data = $this->players[$player->getUniqueId()->toString()] ?? null;
if($data !== null){
    $data->coins += 5; // libdb sends the UPDATE at the end of the tick
}
```

For a quick test, put `$data->coins += 5;` in `onJoin` after `$this->players[$uuid] = $data;`, join twice and watch
`/coins` count up. Remove it again afterwards.

*Listing the homes* (a `/homes` command: add it to `plugin.yml` and as a `case "homes":` that calls this method).
`findBy()` reads many rows and `orderBy:` sorts them:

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

## 5. Three common mistakes

| Mistake | What you see |
|---------|--------------|
| `try` around `Await::f2c(...)` instead of inside the function | the exception is not caught, the server logs `SOFe\AwaitGenerator\AwaitException: Unhandled async exception: <the message of your exception>` |
| calling a libdb method without `yield from` | nothing, the query is never sent (the entity write methods are the exception, see above) |
| passing the whole config to `Database::create()` | `InvalidArgumentException: database section is missing or is not a map of settings` |

## 6. Run it on a server

The folder of section 1 is source code, not yet a plugin that can run: **libdb and await-generator are not in it**, and
PocketMine only knows the classes of the plugin itself. Without them the server stops at the first use of
`Database` with `Class "kim\present\libdb\Database" not found`. This section gets them in: first a quick test
phar for your own server (Step 0 and A), then [Try it](#try-it), and **after that** the optional parts: a release with the
libraries shaded (B) and the DevTools plugin. Start with the quick test.

**Verified on a real server.** The commands of this section are run on a real server by the CI of the repository
(see [for contributors](#for-contributors)).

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

- `dev-main` is the `main` branch of the repository. Composer accepts an explicit `dev-` constraint on a direct
  requirement without a lower `minimum-stability`. If your Composer version still complains about stability, add
  `"minimum-stability": "dev"` and `"prefer-stable": true` to the same file.
- **When `0.1.0` is tagged,** change `"dev-main"` to `"~0.1.0"` (patch releases only, see
  [Stability](stability.md#versions)), delete `minimum-stability` if you added it, and run
  `composer update presentkim/libdb`. A plugin that you publish should depend on a tag, not on `dev-main`.
- `replace` tells Composer that the server provides PocketMine-MP (libdb lists `pocketmine/pocketmine-mp` as a
  requirement), so Composer does not download PocketMine into your plugin.

Then run `composer install --no-dev` in the plugin folder. It creates `vendor/` with libdb and `sof3/await-generator`.

**If your development machine has PHP below 8.4.** Composer checks the PHP of the machine where you run it, not the PHP
of your server. A typical beginner has PHP 8.3 on the laptop and 8.4 binaries on the server, and then Composer stops with
`presentkim/libdb dev-main requires php ^8.4 -> your php version (8.3.x) does not satisfy that requirement`. Tell Composer
to skip that one check:

```sh
composer install --no-dev --ignore-platform-req=php
```

If Composer also names missing extensions (`ext-sqlite3`, `ext-mysqli`, `ext-pmmpthread`: your laptop may lack them, the
server has them), add `--ignore-platform-req='ext-*'`; the option can be repeated:

```sh
composer install --no-dev --ignore-platform-req=php --ignore-platform-req='ext-*'
```

(This is the syntax of Composer 2; `--ignore-platform-reqs` with an `s` ignores every requirement at once.) Use the same
flags on every Composer command of this page that installs (`composer update` later, and the `composer install` in the
build folder of B). The flag only silences the check on your machine: **the server must still run PHP 8.4**, see
[Getting PHP 8.4](#getting-php-84).

### A. A quick test on your own server (no shading)

Fine for trying this tutorial. Do not publish a plugin built this way: two plugins that bundle different versions of the
same library would clash.

1. **Load the autoloader first.** The first line of `onEnable()` in `Main.php` (it is in the file of section 1) is
   `require_once $this->getFile() . "vendor/autoload.php";`. The server only knows the classes in `src/` of the plugin,
   so this line is what makes libdb and await-generator visible. `getFile()` is the path of the plugin,
   `phar://.../CoinsHomes.phar/` when the plugin is a phar, with a slash at the end. The line is needed in the shaded
   release (B) too, because the shaded libraries are in `vendor/` as well.

   **The worker threads need no code from you.** A worker thread starts with the server's class loader only, so it
   does not see the autoloader that your `require_once` registered. libdb handles it: `Database::create()` looks for
   the Composer autoloader that loaded libdb and each worker thread loads that `vendor/autoload.php` first. (Without
   that, the first query killed the worker with `Class "kim\present\libdb\thread\JobCodec" not found`: that is what the
   first real-server run showed.) This also works in the shaded build, where the class names are prefixed.
2. **Make the phar.** PocketMine-MP loads a plugin from a `.phar` out of the box. The short script `build.php` (shown
   below this list) packs the folder (it needs `plugin.yml` and `vendor/` in it) and checks the result. Save it next to
   the plugin folder, **not inside it**, and write the phar there too: the script packs everything in the folder, so a
   phar inside it would be packed into itself. Extra files in the phar (`composer.json`, `composer.lock`) are harmless:

   ```sh
   php -d phar.readonly=0 build.php CoinsHomes CoinsHomes.phar
   ```

   You should see a line such as `CoinsHomes.phar: 1234 files, plugin.yml and vendor/autoload.php included: yes`. Without
   `-d phar.readonly=0` PHP stops with `creating archive "CoinsHomes.phar" disabled by the php.ini setting phar.readonly`.
   (Run on a copy of the quick start, the script packed `plugin.yml`, `resources/`, `src/` and `vendor/`.)
3. **Copy `CoinsHomes.phar` to the server's `plugins/` folder** and continue with [Try it](#try-it) right below.

`build.php`, saved next to the plugin folder:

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

### Try it

1. Copy the `.phar` to the server's `plugins/` folder, start the server and read the log.
   You want a line `Enabling CoinsHomes` and no `ERROR` after it; libdb then creates `plugin_data/CoinsHomes/data.sqlite`.
   If the log says `Class "kim\present\libdb\Database" not found`, the libraries are not inside the plugin (step A.3
   missing, or the build left out `vendor/`).
2. Join and run `/coins`, then `/sethome base` and `/home base`. You should see `Coins: 0` (a new player starts with 0
   coins), `Home base saved`, and you are teleported to where you saved the home. `/delhome base` followed by `/home base`
   answers `No home called base`.
3. Run `/sethome base` again, stop the server (`stop`, not a crash) and start it again. `/home base` still works: the
   data survived the restart. To see the coins change, use [the snippet](#snippets-that-are-not-in-the-plugin).

With `type: mysql` the same code runs against a MySQL server. Nothing else changes. If the log shows `Cannot create the
tables: Failed to connect to MySQL: ...`, see [Where errors show up](#where-errors-show-up).

It runs. Now, if you publish the plugin, make a release with the shaded libraries in **B** below.

### B. A release (shaded phar)

Optional, and only when you publish the plugin: the quick test of A works on your own server.

1. **Easiest: start from the [plugin template](https://github.com/presentkim-pm/plugin-template).** Put the files of
   section 1 into its `src/` and `resources/`, require libdb as in Step 0, and let its release workflow build the phar:
   it packs the Composer libraries and shades their namespaces for you (see [the README](../README.md#install)).
2. **Without the template,** shade with [php-scoper](https://github.com/humbug/php-scoper). The idea: copy the plugin
   to a build folder, `composer install --no-dev` there, let php-scoper rewrite `src/` **and** `vendor/` so that
   `kim\present\libdb` and `SOFe\AwaitGenerator` become `coinshomes\libs\kim\present\libdb` and so on, regenerate the
   autoloader, then pack with the same `build.php`. Two things must stay unshaded: `pocketmine\*` and `pmmp\*` (the
   server), and your own namespace (`coinshomes`), so that `main:` in `plugin.yml` still matches.

   `scoper.inc.php` (below this list), then the commands:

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

   **Verified:** these commands were run with php-scoper 0.18.20 (the `php-scoper.phar` of its GitHub release) and
   Composer 2, on the plugin of section 1, and the shaded `CoinsHomes.phar` was started on an Axolotl-PM 5.51 server: the
   log says `Enabling CoinsHomes`, the worker thread runs and `data.sqlite` gets its tables. Notes from that run:
   - `composer.lock` exists because Step 0 ran `composer install` (the `cp` fails without it).
   - `php-scoper` here means `php php-scoper.phar` (or the binary you installed).
   - If the log says `Class "..." not found`, a namespace was missed in `exclude-namespaces`. The server's classes are
     `pocketmine\*` and `pmmp\*`; your own namespace stays unshaded so that `main:` of `plugin.yml` still matches.
   - Entities are classes of your plugin, so they are rewritten to use the shaded `Entity` and attribute classes.
   - Check the phar before you ship it: `vendor/composer/autoload_classmap.php` in it must list the prefixed names, for
     example `coinshomes\libs\kim\present\libdb\Database`.
   The template of option 1 does all of this too.

`scoper.inc.php`, saved next to the plugin folder (it is copied into the build folder by the commands above):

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

You do not need this: `build.php` above is the default way. The DevTools route is for people who want to run a plugin as a
folder. PocketMine-MP loads plugins from a plain folder only when a folder-plugin
loader is installed, and the DevTools plugin provides one (it also has a `/makeplugin` command that packs a loaded
plugin folder into a phar, which makes `build.php` unnecessary). DevTools is itself a plugin that you install:

1. Get `DevTools.phar` for your server version, from the DevTools project of PocketMine-MP (`pmmp/DevTools` on GitHub;
   look there for its release downloads). Or build it from the server's source, which is how the server project builds
   it: clone the server repository **with submodules** (`git clone --recursive https://github.com/axolotl-pm/PocketMine-MP`),
   run `composer install`, then `composer make-devtools`. That script (see `composer.json` of the repository) runs
   `php -dphar.readonly=0 tests/plugins/DevTools/src/ConsoleScript.php --make ./ --relative tests/plugins/DevTools --out plugins/DevTools.phar`,
   so the phar appears in the `plugins/` folder of that checkout.
2. Copy `DevTools.phar` into your server's `plugins/` folder and restart the server. The log then lists `DevTools`.
3. Put the plugin folder (**with `vendor/` inside**, from Step 0) into `plugins/`, or run `/makeplugin CoinsHomes` and use
   the phar that the command reports. (This route is not checked against a running DevTools here: its own README has the exact output folder.)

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

You never need these to follow this page. The files of this page are real files of the repository, in
[`tests/docs`](https://github.com/presentkim-pm/libdb/tree/main/tests/docs) (`coinshomes` is this plugin, `packaging` holds
`build.php` and `scoper.inc.php`). PHPStan analyses them, `DocsExamplesTest` checks that this page shows them exactly as
they are, and the CI job "Real server (PocketMine)" (`tests/server/run.sh docs`) builds the plugin with the commands of
section 6 B and starts it on a real server, see [Compatibility](compatibility.md#what-the-real-server-job-runs).
