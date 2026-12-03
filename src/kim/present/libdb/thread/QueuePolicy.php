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

namespace kim\present\libdb\thread;

/**
 * The rule of the queue limit. It protects the server from a flood of independent queries, so it only applies to work
 * that is not bound to a slot. Work of a transaction (including its COMMIT and ROLLBACK) goes to the connection that
 * the transaction reserved: refusing it would leave the transaction open on a pooled connection.
 *
 * @internal
 */
final class QueuePolicy{
    private function __construct(){}

    /**
     * @param int|null $slot   the reserved slot of the work, null for work that may run on any free connection
     * @param int      $queued the number of queries that are running or waiting
     * @param int      $limit  the configured queue-limit
     */
    public static function rejects(?int $slot, int $queued, int $limit) : bool{
        return $slot === null && $queued >= $limit;
    }
}
