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

use kim\present\libdb\entity\attribute\Counter;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Version;
use kim\present\libdb\entity\Entity;

/** An entity for several servers: an optimistic lock and counters. */
#[TableName("wallets")]
final class Wallet extends Entity{
    #[Id]
    public string $owner;
    #[Version]
    public int $version = 0;
    #[Counter]
    public int $coins = 0;
    #[Counter]
    public float $gems = 0.0;
    public string $note = "";
}
