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

use Closure;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\QueryResult;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\SqlException;

/**
 * Runs compiled queries on connection slots and hands the results back on the main thread.
 * A slot is one connection (one worker thread). Callbacks always run on the main thread.
 *
 * @internal
 */
interface Executor{
    /**
     * Queues a query. A null slot means any slot that is not reserved; the query waits in a main-thread queue while
     * all of them are reserved. A reserved slot only runs the queries submitted for it, in submission order.
     *
     * @param Closure(QueryResult) : void $onSuccess
     * @param Closure(DatabaseException) : void $onError
     */
    public function submit(CompiledQuery $query, ?int $slot, Closure $onSuccess, Closure $onError) : void;

    /**
     * Queues queries that run in order on one connection with one round trip. Scheduling is the same as for
     * {@link submit()}. With $wrap the worker runs them in their own transaction and rolls everything back when one
     * fails; without it they run inside the transaction already open on the slot.
     *
     * @param list<CompiledQuery> $queries
     * @param Closure(list<QueryResult>) : void $onSuccess the results, in the order of the queries
     * @param Closure(DatabaseException) : void $onError
     */
    public function submitBatch(array $queries, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void;

    /** Reserves a free slot for a transaction, or returns null if there is none right now. */
    public function reserve() : ?int;

    /** Whether a query without a slot could start now, that is, whether a slot is neither reserved nor out of order. */
    public function hasFreeSlot() : bool;

    /**
     * Hands the answers that arrived to their callbacks and checks the health of the workers. The server calls it
     * regularly, so that a crashed worker is noticed and its queries fail even when no other query is running.
     */
    public function poll() : void;

    /** Gives a reserved slot back and lets the queries that waited for a free slot run. */
    public function release(int $slot) : void;

    /** Blocks until every submitted query has finished and its callback ran, including the ones submitted by callbacks. */
    public function waitAll() : void;

    /**
     * Stops the workers and closes the connections after the pending queries finished. Queries that are still waiting
     * for a slot fail with a DatabaseClosedException. Safe to call twice.
     */
    public function close() : void;

    /** Returns how many queries wait in the server for a free connection. */
    public function getWaitingCount() : int;

    /**
     * Returns the queries in flight (sent to the worker, no answer yet) of each worker, in slot order.
     *
     * @return list<int>
     */
    public function getWorkerLoad() : array;
}
