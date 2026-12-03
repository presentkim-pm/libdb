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

use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Index;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Transient;
use kim\present\libdb\entity\attribute\Unique;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

#[TableName("users")]
final class User extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(32), Unique]
    public string $name;
    #[Index]
    public int $coins = 0;
    public ?string $nick = null;
    public bool $active = true;
    public Rank $rank = Rank::MEMBER;
    /** @var list<string> */
    public array $tags = [];
    #[Transient]
    public int $cacheOnly = 0;
}
