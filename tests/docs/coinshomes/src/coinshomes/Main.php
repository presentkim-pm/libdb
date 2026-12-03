<?php

declare(strict_types=1);

namespace coinshomes;

use Closure;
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
use Throwable;

final class Main extends PluginBase implements Listener{
    private Database $db;
    private bool $ready = false;
    /** @var list<array{Closure() : void, Closure(Throwable) : void}> coroutines that wait for the tables */
    private array $waiting = [];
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

        Await::f2c(function() : Generator{
            try{
                yield from $this->db->entities(PlayerData::class)->createTable();
                yield from $this->db->entities(Home::class)->createTable();
            }catch(DatabaseException $e){
                $this->getLogger()->error("Cannot create the tables: " . $e->getMessage());
                foreach($this->waiting as [, $reject]){
                    $reject($e);
                }
                $this->waiting = [];
                $this->getServer()->getPluginManager()->disablePlugin($this);
                return;
            }
            $this->ready = true;
            foreach($this->waiting as [$resolve]){
                $resolve();
            }
            $this->waiting = [];
        });
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
    }

    protected function onDisable() : void{
        if(!isset($this->db)){
            return;
        }
        try{
            $this->db->close(); // blocks until the unsaved data is written
        }catch(EntityFlushException $e){
            $this->getLogger()->error("Not everything was saved: " . $e->getMessage());
        }
    }

    /**
     * Returns when the tables exist. A player can join before that when the database is slow.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException if the tables could not be created
     */
    private function awaitReady() : Generator{
        if($this->ready){
            return;
        }
        yield from Await::promise(function(Closure $resolve, Closure $reject) : void{
            $this->waiting[] = [$resolve, $reject];
        });
    }

    public function onJoin(PlayerJoinEvent $event) : void{
        $player = $event->getPlayer();
        $uuid = $player->getUniqueId()->toString();
        Await::f2c(function() use ($player, $uuid) : Generator{
            try{
                yield from $this->awaitReady();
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
        if(!$this->ready){
            $sender->sendMessage("The database is not ready yet, try again in a moment");
            return true;
        }
        $uuid = $sender->getUniqueId()->toString();
        switch($command->getName()){
            case "coins":
                // commands run synchronously: the loaded row is the cache, and it may not be loaded yet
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
