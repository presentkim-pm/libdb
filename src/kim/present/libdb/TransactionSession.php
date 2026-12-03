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
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\entity\EntityContext;
use kim\present\libdb\thread\Executor;
use LogicException;
use SOFe\AwaitGenerator\Await;

/**
 * What {@link Database::transaction()} needs of a transaction besides the queries: the connection slot, the entity
 * context, and the end of the transaction. The {@link Transaction} that the body receives holds the session and
 * shows none of this.
 *
 * @internal
 */
final class TransactionSession implements QueryRunner{
    private bool $finished = false;
    private bool $committed = false;
    private readonly EntityContext $entityContext;

    public function __construct(
        private readonly Executor $executor,
        private readonly Dialect $dialect,
        private readonly int $slot,
        EntityContext $databaseContext
    ){
        $this->entityContext = new EntityContext(
            $this,
            null,
            false,
            $databaseContext,
            endedMessage: "The transaction has already finished"
        );
    }

    public function getDialect() : Dialect{
        return $this->dialect;
    }

    public function getEntityContext() : EntityContext{
        return $this->entityContext;
    }

    /**
     * @return Generator<mixed, mixed, mixed, QueryResult>
     * @throws SqlException when the database rejects the query
     * @throws LogicException if the transaction has already finished
     */
    public function run(CompiledQuery $query) : Generator{
        if($this->finished){
            throw new LogicException("The transaction has already finished");
        }
        $result = yield from Await::promise(
            function(Closure $resolve, Closure $reject) use ($query) : void{
                $this->executor->submit($query, $this->slot, $resolve, $reject);
            }
        );
        return $result instanceof QueryResult ? $result : throw new LogicException("The executor returned no result");
    }

    /**
     * @param list<CompiledQuery> $queries
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>>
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
            function(Closure $resolve, Closure $reject) use ($queries) : void{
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
     * Writes the entity changes of the transaction, before COMMIT.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     */
    public function flushEntities() : Generator{
        yield from $this->entityContext->flush();
    }

    /** Called after COMMIT succeeded. */
    public function markCommitted() : void{
        $this->committed = true;
    }

    /** Called when the transaction ends, committed or not: the entities go back to the database. */
    public function finish() : void{
        $this->finished = true;
        $this->entityContext->end($this->committed);
    }

    /** Called after the connection was given back: resumes the coroutines that wait for this transaction to end. */
    public function resumeWaiters() : void{
        $this->entityContext->resumeWaiters();
    }
}
