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
use kim\present\libdb\schema\ReferenceOption;
use kim\present\libdb\schema\Table;

final class Posts extends Table{
    /** @var Column<int> */
    public readonly Column $id;
    /** @var Column<int> */
    public readonly Column $userId;
    /** @var Column<string> */
    public readonly Column $title;

    public function __construct(Users $users){
        parent::__construct("posts");
        $this->id = $this->long("id")->autoIncrement()->primaryKey();
        $this->userId = $this->integer("user_id")->references($users->id, ReferenceOption::CASCADE);
        $this->title = $this->varchar("title", 100);
        $this->uniqueIndex($this->userId, $this->title);
    }
}
