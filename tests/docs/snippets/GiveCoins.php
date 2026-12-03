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

use Generator;
use kim\present\libdb\entity\EntityRepository;

/** The coin change of a command in docs/getting-started.md ("Changing coins from a command"). The page shows the marked region, as it is. */
final class GiveCoins{
    //# begin give
    /**
     * What a command such as `/givecoins <player> <amount>` does with the row of a player, online or not: change the
     * property, then wait until it is written, so that the message that follows is true.
     *
     * @param EntityRepository<PlayerRow> $repo
     *
     * @return Generator<mixed, mixed, mixed, int> the new balance
     */
    public static function give(EntityRepository $repo, string $uuid, int $amount) : Generator{
        $data = yield from $repo->findOrCreate(["uuid" => $uuid]); // the object that is loaded already, if there is one
        $data->coins += $amount;                                   // the whole update
        yield from $repo->save($data);                             // send it now and wait for it
        return $data->coins;
    }
    //# end give
}
