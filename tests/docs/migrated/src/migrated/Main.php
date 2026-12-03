<?php

declare(strict_types=1);

namespace migrated;

use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\entity\EntityFlushException;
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
        }catch(EntityFlushException $e){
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
