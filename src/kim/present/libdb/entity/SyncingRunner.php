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

namespace kim\present\libdb\entity;

use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\QueryResult;
use kim\present\libdb\QueryRunner;

/**
 * Runs the queries of {@link EntityRepository::query()}: before each one it waits for the entity writes that are on
 * their way and sends what is waiting, so that the query sees the changes made before it.
 *
 * @internal
 */
final class SyncingRunner implements QueryRunner{
    public function __construct(private readonly EntityContext $context){}

    public function getDialect() : Dialect{
        return $this->context->getRunner()->getDialect();
    }

    /**
     * @return Generator<mixed, mixed, mixed, QueryResult>
     */
    public function run(CompiledQuery $query) : Generator{
        yield from $this->context->syncForRead();
        return yield from $this->context->getRunner()->run($query);
    }

    /**
     * @param list<CompiledQuery> $queries
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>>
     */
    public function runBatch(array $queries) : Generator{
        yield from $this->context->syncForRead();
        return yield from $this->context->getRunner()->runBatch($queries);
    }
}
