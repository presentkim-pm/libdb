<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\libdb\tests\docs\snippets;

use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;
use Logger;

/** The shutdown snippet of docs/errors.md. The page shows the marked region, as it is. */
final class Shutdown{
    public function __construct(
        private readonly Database $db,
        private readonly Logger $logger
    ){}

    /** What PocketMine calls when the plugin is disabled. */
    public function disable() : void{
        $this->onDisable();
    }

    //# begin shutdown
    protected function onDisable() : void{
        try{
            $this->db->close();
        }catch(DatabaseException $e){
            $this->logger->error("Not everything was saved: " . $e->getMessage());
        }
    }
    //# end shutdown
}
