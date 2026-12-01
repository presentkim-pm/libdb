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

namespace kim\present\libdb\tests\dsl;

use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;

/** A table with a composite primary key. */
final class Scores extends Table{
    /** @var Column<string> */
    public readonly Column $player;
    /** @var Column<string> */
    public readonly Column $game;
    /** @var Column<int> */
    public readonly Column $score;

    public function __construct(){
        parent::__construct("scores");
        $this->player = $this->varchar("player", 32);
        $this->game = $this->varchar("game", 32);
        $this->score = $this->integer("score")->default(0);
        $this->primaryKey($this->player, $this->game);
    }
}
