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
use kim\present\libdb\entity\Entity;
use kim\present\libdb\entity\EntityContext;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\query\QueryBuilderTrait;
use kim\present\libdb\query\RawQuery;
use kim\present\libdb\thread\Executor;
use LogicException;
use SOFe\AwaitGenerator\Await;

/**
 * The queries of one database transaction, all running on the same connection.
 * It is handed to the body of {@link Database::transaction()} and stops working when the body ends.
 * Nested transactions are not supported.
 */
final class Transaction implements QueryRunner{
    use QueryBuilderTrait;

    private bool $finished = false;
    private readonly EntityContext $entityContext;

    /**
     * @internal created by {@link Database::transaction()}
     */
    public function __construct(
        private readonly Executor $executor,
        private readonly Dialect $dialect,
        private readonly int $slot
    ){
        $this->entityContext = new EntityContext($this, null, false);
    }

    public function getDialect() : Dialect{
        return $this->dialect;
    }

    /**
     * Runs the query on the connection of this transaction.
     *
     * @return Generator<mixed, mixed, mixed, QueryResult>
     * @throws SqlException when the database rejects the query
     * @throws LogicException if the transaction has already finished
     */
    public function run(CompiledQuery $query) : Generator{
        if($this->finished){
            throw new LogicException("The transaction has already finished");
        }
        $result = yield from Await::promise(
            function(\Closure $resolve, \Closure $reject) use ($query) : void{
                $this->executor->submit($query, $this->slot, $resolve, $reject);
            }
        );
        return $result instanceof QueryResult ? $result : throw new LogicException("The executor returned no result");
    }

    /**
     * Runs the queries in order on the connection of this transaction with one round trip to the worker. They are
     * part of this transaction: if one of them fails, the error is thrown and the body decides whether the
     * transaction rolls back (an uncaught error does).
     *
     * @param list<CompiledQuery> $queries
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>> the result of each query, in the same order
     * @throws SqlException when the database rejects one of the queries
     * @throws LogicException if the transaction has already finished
     */
    public function runBatch(array $queries) : Generator{
        if($this->finished){
            throw new LogicException("The transaction has already finished");
        }
        if(count($queries) === 0){
            return [];
        }
        $results = yield from Await::promise(
            function(\Closure $resolve, \Closure $reject) use ($queries) : void{
                $this->executor->submitBatch($queries, false, $this->slot, $resolve, $reject);
            }
        );
        $list = [];
        if(is_array($results)){
            foreach($results as $result){
                if(!$result instanceof QueryResult){
                    throw new LogicException("The executor returned a malformed batch result");
                }
                $list[] = $result;
            }
        }
        return count($list) === count($queries) ? $list : throw new LogicException("The executor returned a malformed batch result");
    }

    /**
     * Creates a raw SQL query that runs inside this transaction.
     *
     * @param string|array<string, string>                  $sql    one SQL, or a map keyed by dialect name
     * @param array<int|string, int|float|string|bool|null> $params list for `?`, map for `:name`
     *
     * @throws \InvalidArgumentException if the parameters do not match the SQL or no SQL fits the dialect
     */
    public function raw(string|array $sql, array $params = []) : RawQuery{
        return RawQuery::create($this, $sql, $params);
    }

    /**
     * Returns the repository of an entity class that runs on this transaction. Its entities are loaded and saved
     * inside the transaction: they are flushed right before COMMIT, never at the end of the tick, and they are
     * detached when the transaction ends (changing them throws a LogicException).
     *
     * @template E of Entity
     *
     * @param class-string<E> $entityClass
     *
     * @return EntityRepository<E>
     * @throws LogicException if the entity or its table cannot be used, or the transaction has finished
     */
    public function entities(string $entityClass) : EntityRepository{
        return $this->entityContext->repository($entityClass);
    }

    /**
     * @internal called by {@link Database::transaction()} before COMMIT
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     */
    public function flushEntities() : Generator{
        yield from $this->entityContext->flush();
    }

    /** @internal called by {@link Database::transaction()} when the transaction ends */
    public function finish() : void{
        $this->finished = true;
        $this->entityContext->close();
    }
}
