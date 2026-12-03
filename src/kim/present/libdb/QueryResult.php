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

namespace kim\present\libdb;

/**
 * The raw result of one {@link CompiledQuery}, as returned by a driver.
 *
 * @internal
 */
final readonly class QueryResult{
    /**
     * @param list<array<string, int|float|string|null>> $rows selected rows, empty unless the mode is SELECT
     * @param int                                         $affectedRows rows changed by CHANGE or INSERT queries
     * @param int|null                                    $insertId last inserted id of INSERT queries
     */
    public function __construct(
        public array $rows = [],
        public int $affectedRows = 0,
        public ?int $insertId = null
    ){}
}
