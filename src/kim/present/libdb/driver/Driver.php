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

namespace kim\present\libdb\driver;

use kim\present\libdb\CompiledQuery;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;

/**
 * One open database connection. Runs inside a worker thread, or in the current thread in direct mode.
 *
 * @internal
 */
interface Driver{
    /**
     * Runs the query and reads its result according to the query mode.
     *
     * @throws SqlException with the failed SQL attached
     */
    public function execute(CompiledQuery $query) : QueryResult;

    /**
     * Runs the queries in order. With $wrap, they run in one transaction that is rolled back when one of them fails;
     * without it, they run inside the transaction that is already open on this connection.
     *
     * @param list<CompiledQuery> $queries
     *
     * @return list<QueryResult> the result of each query, in the same order
     * @throws SqlException with the failed SQL attached
     */
    public function executeBatch(array $queries, bool $wrap) : array;

    /** Closes the connection. The driver must not be used afterwards. */
    public function close() : void;
}
