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
    Async SQL for PocketMine-MP 5: write the class of a row and libdb does the rest, with a typed query DSL and raw SQL for special cases, on SQLite and MySQL

[Packagist][packagist-url] · [Documentation](docs/README.md) · [Getting started](docs/getting-started.md) · [Changelog](CHANGELOG.md) · [Report a bug][issues-url] · [Request a feature][issues-url]

  </p>
</div>

```php
#[TableName("users")]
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

An async SQL library for plugins that replaces [poggit/libasynql][libasynql-url]. Queries run on worker threads and come
back as [await-generator][await-generator-url] generators, so the server thread is never blocked.

- **Write the class, nothing else** : typed public properties and a few attributes. libdb creates the table, loads rows as
  objects and tracks your changes. Everything of a tick is sent in one batch, and loaded rows stay in memory only while your code holds them (weak
  references)
- **Typed query DSL and raw SQL** : joins, aggregates and upserts with typed columns, or plain SQL with `?` and `:name`
  parameters when you want full control
- **SQLite and MySQL** : the same code runs on both. A MySQL pool is configurable, SQLite uses one connection
- **Transactions, migrations, libasynql-friendly** : `$db->transaction()`, numbered `$db->migrate()` steps, and the same
  config section and `.sql` query files as libasynql

-----

## 📦 Requirements

| Requirement | Version |
|-------------|---------|
| PHP | **8.4 or newer**, with `sqlite3` and/or `mysqli` for the database you use |
| Server | [axolotl-pm/PocketMine-MP][axolotl-url] 5.51 or newer, with `pmmpthread` (CI runs a real 5.51.3 server and the unit tests on 5.51.2). Stock `pocketmine/pocketmine-mp` 5.x is **not tested**: `composer.json` allows it (`^5.0`), but no CI job runs on it, and it may ship an older PHP than 8.4. Test on your server first, see [Compatibility](docs/compatibility.md) |
| Library | [`sof3/await-generator`](https://packagist.org/packages/sof3/await-generator) 3.6.1 or newer (Composer installs it) |
| Database | SQLite 3.24 or newer, or MySQL 8.0 or newer (CI runs 8.0, 8.4 and 9.7). MariaDB is expected to work but is not in CI. See [Compatibility](docs/compatibility.md) |

> [!IMPORTANT]
> libdb needs PHP 8.4, so **your server must run PHP 8.4**. Many hosts still ship PHP 8.2 or 8.3 with PocketMine-MP 5.
> Run the PHP that **starts your server** with `-v`. If it is older, get a PHP 8.4 build: see
> [Getting PHP 8.4](docs/getting-started.md#getting-php-84). On an older PHP, libdb cannot load: Composer stops with
> `Your Composer dependencies require a PHP version ">= 8.4.0"`.

## Install

**libdb has no tagged release yet**, so the usual `composer require presentkim/libdb:~0.1.0` finds no version
until `0.1.0` is tagged. Until then:

```sh
composer require presentkim/libdb:dev-main
```

The package is on [Packagist][packagist-url], and Composer accepts an explicit `dev-main` for a direct requirement. If
it still complains about stability, add `"minimum-stability": "dev"` and `"prefer-stable": true` to your `composer.json`.

**After `0.1.0` is tagged**, depend on the tag, not on the branch: replace `dev-main` with `~0.1.0` (patch releases only,
see [Stability](docs/stability.md#versions)), remove `minimum-stability` again if you added it, and run
`composer update presentkim/libdb`:

```sh
composer require presentkim/libdb:~0.1.0
```

libdb is a *virion*: a library that is packed into your plugin's phar. Plugins built from
[presentkim-pm/plugin-template][plugin-template-url] bundle Composer libraries into the phar with shaded namespaces at
release, so `composer require` is all they need.

Without it, pack `vendor/` into your phar and shade `kim\present\libdb` and `SOFe\AwaitGenerator` into a namespace of your
own (for example with [humbug/php-scoper](https://github.com/humbug/php-scoper)), so that two plugins that bundle different
versions do not clash. Do not shade `pocketmine\*`, `pmmp\thread\*` or the PHP extensions. Entities are classes of your
plugin, so they are shaded with it. The concrete steps are in
[Getting started, section 6](docs/getting-started.md#6-run-it-on-a-server): a `build.php` that makes the phar, a
php-scoper config and the commands. (If your development machine has PHP below 8.4 and the server has 8.4, add
`--ignore-platform-req=php` to `composer`, see [Step 0](docs/getting-started.md#step-0-require-libdb-before-and-after-the-first-release).)

-----

## 🚀 Quick start

A plugin that gives every joining player 10 coins and remembers them (a demo: a real plugin would give coins for something
the player did). Every file is shown below whole, so you can copy them: you do not need to open the repository.
(Build steps: after `composer require`, pack the folder into a phar as in
[Getting started, section 6](docs/getting-started.md#6-run-it-on-a-server). In a hurry? Its
[fast path](docs/getting-started.md#fast-path-from-nothing-to-a-running-plugin) is a checklist of eight steps.)

`plugin.yml`:

```yaml
name: Quickstart
version: 1.0.0
api: 5.0.0
main: quickstart\Main
```

`resources/config.yml` (the `database:` section is what you pass to libdb, see [Configuration](docs/configuration.md)):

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
    schema: quickstart
  # MySQL only: how many connections to open. SQLite always uses one
  worker-limit: 2
```

`src/quickstart/PlayerData.php`: one class is one table, public properties are the columns.

```php
<?php

declare(strict_types=1);

namespace quickstart;

use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

#[TableName("player_data")]
final class PlayerData extends Entity{
    #[Id, Varchar(36)]
    public string $uuid;
    public int $coins = 0;
}
```

`src/quickstart/Main.php`:

```php
<?php

declare(strict_types=1);

namespace quickstart;

use Generator;
use kim\present\libdb\Database;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\plugin\PluginBase;
use SOFe\AwaitGenerator\Await;

final class Main extends PluginBase implements Listener{
    private Database $db;

    protected function onEnable() : void{
        // PocketMine does not load the vendor/ folder of a plugin: this line makes libdb and await-generator visible
        require_once $this->getFile() . "vendor/autoload.php";
        $this->saveDefaultConfig();
        $this->db = Database::create($this, $this->getConfig()->get("database"));
        Await::f2c(function() : Generator{
            yield from $this->db->entities(PlayerData::class)->createTable();
        });
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
    }

    protected function onDisable() : void{
        $this->db->close(); // saves what is unsaved, waits for the pending queries, closes the connections
    }

    public function onJoin(PlayerJoinEvent $event) : void{
        $player = $event->getPlayer();
        Await::f2c(function() use ($player) : Generator{
            // the stored row, or a new one that is inserted at the end of the tick
            $data = yield from $this->db->entities(PlayerData::class)->findOrCreate([
                "uuid" => $player->getUniqueId()->toString()
            ]);
            // a demo: every join gives 10 coins. Assigning is all it takes, libdb sends the UPDATE for you
            $data->coins += 10;
            if($player->isConnected()){
                $player->sendMessage("You have " . $data->coins . " coins");
            }
        });
    }
}
```

The `require_once` line in `onEnable()` is needed in **every** build: PocketMine does not load the `vendor/` folder of a
plugin, so without it the server stops at the first use of libdb with `Class "kim\present\libdb\Database" not found`.
Keep it in the shaded release build too.

`yield from` and `Await::f2c()` come from await-generator: a function that waits for the database is a generator, and
[the primer](docs/getting-started.md#await-generator-in-2-minutes) explains them in two minutes. Join, then restart the
server: the coins are still there, in `plugin_data/Quickstart/data.sqlite`.

This minimal plugin has no error handling: if the database fails, the error ends up in the server log and the player gets
no message. A player who joins while `createTable()` is still running is safe: libdb makes the queries of that entity wait for it.
[Getting started](docs/getting-started.md) shows `try` / `catch`, commands and a safe `close()`.

-----

## 📚 Documentation

New here? Read [Getting started](docs/getting-started.md). The [documentation index](docs/README.md) says which page is
for whom (new plugin, moving from libasynql, running a server) and in which order to read them.

| Page | What is in it |
|------|---------------|
| [Getting started](docs/getting-started.md) | The full first plugin (coins and homes), await-generator primer, errors, shutdown |
| [Configuration](docs/configuration.md) | Every config key with type and default, sizing the pool, PHP constructors |
| [Entities](docs/entities.md) | Attributes, types, lifecycle, **when SQL is sent**, **guarantees**, finders, one-to-many rows, performance tips |
| [Queries](docs/queries.md) | Table classes, the typed DSL, raw SQL with list parameters, query files |
| [Transactions](docs/transactions.md) | Threads, ordering, isolation, read-modify-write, retries |
| [Several servers](docs/multi-server.md) | Cache staleness, `#[Version]`, `#[Counter]`, `findOrCreate` races |
| [Errors](docs/errors.md) | The exception hierarchy, which call throws what, one table of error codes, failed flushes, outcome-unknown recipe, shutdown time |
| [Schema](docs/schema.md) | Table creation and the start-up check, adding columns, migrations, collation |
| [SQLite and MySQL differences](docs/dialects.md) | String length, integer width, JSON, collation, `LIKE`, upsert, generated ids, DDL in transactions, `IN` limits |
| [Moving from libasynql](docs/libasynql.md) | What carries over, a worked before/after plugin, call mapping, behaviour differences, checklist |
| [Observability](docs/observability.md) | Statistics, slow queries, error hook, debug log |
| [Operating on MySQL and SQLite](docs/mysql.md) | Idle timeouts, `max_allowed_packet`, lock waits, the grants the account needs, failover and proxies, SQLite durability and backups |
| [Performance](docs/performance.md) | Measured numbers, sizing the pool, batches, memory |
| [API reference](docs/reference.md) | Every public class, method and attribute with its `@throws`, generated from the docblocks |
| [Stability](docs/stability.md) | What is public API, the data formats libdb writes, deprecation |
| [Upgrading libdb](docs/stability.md#upgrading-libdb) | Upgrading between minors, reading the Changelog, mixed versions on one database, rollback |
| [Compatibility](docs/compatibility.md) | Supported PHP, SQLite, MySQL and MariaDB versions, what CI tests |
| [Glossary](docs/glossary.md) | Tick, flush, batch, managed, detached, identity map, WAL, ... |

The [API reference](docs/reference.md) lists every public method. It starts with an index of the classes: begin with
[`Database`](docs/reference.md#database) and
[`EntityRepository`](docs/reference.md#entityrepository). New to the words? The [glossary](docs/glossary.md) explains tick, flush, batch and the rest.

### Security

Report a vulnerability privately through GitHub, not in a public issue: see [SECURITY.md](SECURITY.md).

### Stability
libdb is **pre-1.0**: a minor version (`0.x`) may contain breaking changes, a patch version does not. The
[stability policy](docs/stability.md) says what counts as public API, which data formats libdb writes into your database
and keeps stable (type mapping, the `libdb_migrations` table, the query-file syntax), and that a deprecated feature
works for at least one minor version before it is removed. Every change is listed in the [Changelog](CHANGELOG.md).

-----

## 🔁 Moving from libasynql

Your `database:` config section and your `-- #` query files work unchanged: load them with `$db->loadQueries()` and call
`$db->named("homes.get", $args)->fetchAll()`. The [migration guide](docs/libasynql.md) has a worked before/after plugin, the
full call mapping, what is different, and a checklist.

-----

## 🧪 Development

For contributors only: you do not need any of this to use libdb.

```sh
composer install --ignore-platform-req='ext-*'
composer analyse   # PHPStan level 9
composer test      # PHPUnit
```

The server's native extensions are not needed for the tests, so `ext-*` requirements are ignored on install. The example
plugins of the docs live in [`tests/docs`](https://github.com/presentkim-pm/libdb/tree/main/tests/docs). The tests check that the pages of Getting started
and the libasynql guide show those files exactly as they are, PHPStan analyses them, and a few recipes (races, schema
change, query files and entities side by side) run against a database. Short snippets on the other pages (transactions,
errors, observability, queries) are **not** executed: they were written against the source, but a change of the API can
leave one behind.

-----

## 📄 License

Distributed under the **MIT** License. See [LICENSE][license-url] for more information.

[packagist-badge]: https://img.shields.io/packagist/v/presentkim/libdb.svg?style=for-the-badge
[packagist-url]: https://packagist.org/packages/presentkim/libdb
[ci-badge]: https://img.shields.io/github/actions/workflow/status/presentkim-pm/libdb/ci.yml?branch=main&style=for-the-badge
[ci-url]: https://github.com/presentkim-pm/libdb/actions/workflows/ci.yml
[stars-badge]: https://img.shields.io/github/stars/presentkim-pm/libdb.svg?style=for-the-badge
[stars-url]: https://github.com/presentkim-pm/libdb/stargazers
[license-badge]: https://img.shields.io/github/license/presentkim-pm/libdb.svg?style=for-the-badge
[license-url]: https://github.com/presentkim-pm/libdb/blob/main/LICENSE
[issues-url]: https://github.com/presentkim-pm/libdb/issues
[axolotl-url]: https://github.com/axolotl-pm/PocketMine-MP
[plugin-template-url]: https://github.com/presentkim-pm/plugin-template
[libasynql-url]: https://github.com/poggit/libasynql
[await-generator-url]: https://github.com/SOF3/await-generator
