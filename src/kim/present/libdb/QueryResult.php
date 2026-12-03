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
 * The result of one statement of `Database::namedBatch()`, one per statement, in the order of the statements.
 * `namedBatch()` runs its statements in generic mode (as `-- #&` init statements such as CREATE TABLE), which reports
 * no rows: `$rows` is empty, `$affectedRows` is 0 and `$insertId` is null for every statement. The list tells you that
 * all statements ran (its length is the number of statements); to read rows or counts use `named()` with
 * `fetchAll()`, `execute()` or `insertId()`, which return plain values and not a `QueryResult`.
 *
 * ```php
 * $results = yield from $db->namedBatch("homes.init"); // a query with two statements
 * count($results);                                      // 2
 * ```
 *
 * The properties are read-only and hold plain PHP values.
 */
final readonly class QueryResult{
    /**
     * @internal libdb creates the results; you only read them
     *
     * @param list<array<string, int|float|string|null>> $rows         the selected rows, column name => value; always
     *                                                                 empty in `namedBatch()` results
     * @param int                                        $affectedRows the rows that the statement changed; always 0
     *                                                                 in `namedBatch()` results
     * @param int|null                                   $insertId     the id that an INSERT created; always null in
     *                                                                 `namedBatch()` results
     */
    public function __construct(
        public array $rows = [],
        public int $affectedRows = 0,
        public ?int $insertId = null
    ){}
}
