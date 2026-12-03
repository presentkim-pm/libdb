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

use Generator;
use kim\present\libdb\dialect\Dialect;

/**
 * Something that can run queries: the {@link Database} itself or a {@link Transaction} pinned to one connection.
 * Plugins only pass it around (for example to {@link query\RawQuery::using()}); the methods are for libdb.
 */
interface QueryRunner{
    /**
     * Returns the dialect used to compile queries for this runner.
     *
     * @internal
     */
    public function getDialect() : Dialect;

    /**
     * Runs the query and returns its result.
     *
     * @internal
     *
     * @return Generator<mixed, mixed, mixed, QueryResult>
     * @throws SqlException when the database rejects the query
     */
    public function run(CompiledQuery $query) : Generator;

    /**
     * Runs the queries in order on one connection as a single unit: inside a transaction (or inside the current one
     * when this runner already is a transaction), with one round trip to the worker. If any query fails, every change
     * of the batch is rolled back and the error is thrown.
     *
     * @internal
     *
     * @param list<CompiledQuery> $queries
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>> the result of each query, in the same order
     * @throws SqlException when the database rejects one of the queries
     */
    public function runBatch(array $queries) : Generator;
}
