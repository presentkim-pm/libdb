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

use Closure;
use Generator;

/**
 * One connection of the pool that is reserved for the caller until it is done: plain statements and transactions run on
 * it, one after the other. What {@link Database::pinned()} hands to its body.
 *
 * @internal
 */
final class PinnedConnection{
    /**
     * @param Closure(CompiledQuery) : Generator<mixed, mixed, mixed, QueryResult>                $runner
     * @param Closure(Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>) : Generator<mixed, mixed, mixed, mixed> $transactor
     */
    public function __construct(
        private readonly Closure $runner,
        private readonly Closure $transactor
    ){}

    /**
     * Runs one statement on the connection, outside of a transaction.
     *
     * @return Generator<mixed, mixed, mixed, QueryResult>
     * @throws SqlException when the database rejects the statement
     */
    public function run(CompiledQuery $query) : Generator{
        return yield from ($this->runner)($query);
    }

    /**
     * Runs the body in a transaction on this connection: it commits when the body returns and rolls back when it
     * throws, like {@link Database::transaction()}.
     *
     * @template T
     *
     * @param Closure(Transaction) : Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T>
     */
    public function transaction(Closure $body) : Generator{
        return yield from ($this->transactor)($body);
    }
}
