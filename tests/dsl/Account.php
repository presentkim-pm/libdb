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

use kim\present\libdb\entity\attribute\Blob;
use kim\present\libdb\entity\attribute\ColumnName;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Index;
use kim\present\libdb\entity\attribute\Long;
use kim\present\libdb\entity\attribute\Text;
use kim\present\libdb\entity\attribute\UniqueIndex;
use kim\present\libdb\entity\Entity;

/**
 * An entity with a readonly string id set by the constructor and the rest of the supported types.
 * The table is named after the class.
 */
final class Account extends Entity{
    public function __construct(
        #[Id]
        public readonly string $uuid
    ){}

    #[Long]
    public int $balance = 0;
    public float $ratio = 1.5;
    #[Text]
    public string $bio = "";
    #[Blob]
    public string $avatar = "";
    #[ColumnName("display_name"), Index("lookup"), UniqueIndex("pair")]
    public string $displayName = "";
    #[Index("lookup"), UniqueIndex("pair")]
    public ?Rank $rank = null;
    /** @var array<string, int>|null */
    public ?array $stats = null;
}
