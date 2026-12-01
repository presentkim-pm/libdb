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

final class Users extends Table{
    /** @var Column<int> */
    public readonly Column $id;
    /** @var Column<string> */
    public readonly Column $name;
    /** @var Column<int> */
    public readonly Column $coins;
    /** @var Column<string|null> */
    public readonly Column $nick;
    /** @var Column<bool> */
    public readonly Column $active;
    /** @var Column<Rank> */
    public readonly Column $rank;
    /** @var Column<array<mixed>|null> */
    public readonly Column $data;

    public function __construct(){
        parent::__construct("users");
        $this->id = $this->integer("id")->autoIncrement()->primaryKey();
        $this->name = $this->varchar("name", 32)->unique();
        $this->coins = $this->integer("coins")->default(0);
        $this->nick = $this->varchar("nick", 32)->nullable();
        $this->active = $this->bool("active")->default(true);
        $this->rank = $this->enum("rank", Rank::class)->default(Rank::MEMBER);
        $this->data = $this->json("data")->nullable();
        $this->index($this->coins);
    }
}
