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
