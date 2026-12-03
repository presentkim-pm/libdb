<?php

declare(strict_types=1);

namespace coinshomes;

use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\entity\EntityFlushException;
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
                // DEMO ONLY, REMOVE BEFORE YOU PUBLISH: this branch lets any player give himself coins. Delete the whole
                // "if" below (and the "add" part of the command in plugin.yml); a real plugin changes coins from its
                // own game logic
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
