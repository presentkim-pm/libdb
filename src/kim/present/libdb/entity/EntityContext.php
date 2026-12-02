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

use Closure;
use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SqlException;
use SOFe\AwaitGenerator\Await;
use Throwable;

/**
 * The entity side of a {@link \kim\present\libdb\Database} or {@link \kim\present\libdb\Transaction}: the stores of
 * its entity classes, and the flush that sends the changes of all of them in one batch.
 *
 * @internal created by the database and the transaction
 */
final class EntityContext{
    /** @var array<class-string<Entity>, EntityStore> */
    private array $stores = [];
    private bool $locked = false;
    /** @var list<Closure(mixed) : void> */
    private array $waiters = [];
    private bool $closed = false;

    /**
     * @param (Closure() : void)|null $onDirty         called whenever there is something to flush, to schedule it
     * @param bool                    $isolateFailures whether a failed batch is retried statement by statement, so that
     *                                                 one bad row cannot block the others. A transaction decides
     *                                                 itself what a failure means
     */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly ?Closure $onDirty,
        private readonly bool $isolateFailures
    ){}

    public function getRunner() : QueryRunner{
        return $this->runner;
    }

    /**
     * Returns the repository of an entity class.
     *
     * @template E of Entity
     *
     * @param class-string<E> $entityClass
     *
     * @return EntityRepository<E>
     * @throws \LogicException if the class cannot be mapped, or the context has ended
     */
    public function repository(string $entityClass) : EntityRepository{
        if($this->closed){
            throw new \LogicException("The transaction has already finished");
        }
        $this->stores[$entityClass] ??= new EntityStore(EntityMetadata::of($entityClass), $this);
        return new EntityRepository($this->stores[$entityClass], $entityClass);
    }

    public function notifyDirty() : void{
        if($this->onDirty !== null){
            ($this->onDirty)();
        }
    }

    public function hasPending() : bool{
        foreach($this->stores as $store){
            if($store->hasPending()){
                return true;
            }
        }
        return false;
    }

    /** Detaches every entity. */
    public function close() : void{
        $this->closed = true;
        foreach($this->stores as $store){
            $store->close();
        }
    }

    /**
     * Sends the changes and the new entities of every store: INSERTs first, then UPDATEs, in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException the first failure
     */
    public function flush() : Generator{
        $errors = [];
        $writes = [];
        foreach($this->stores as $store){
            array_push($writes, ...$store->collectInserts($errors));
        }
        foreach($this->stores as $store){
            array_push($writes, ...$store->collectUpdates($errors));
        }
        yield from $this->execute($writes, $errors);
    }

    /**
     * Flushes if something is waiting to be sent, so that a query sees the changes made before it.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     */
    public function flushIfPending() : Generator{
        if($this->hasPending()){
            yield from $this->flush();
        }
    }

    /**
     * Runs the statements in one batch, one batch at a time, and tells each write how it went. Then throws the first
     * error of `$errors` or of the statements.
     *
     * @param list<PendingWrite> $writes
     * @param list<Throwable>    $errors errors from building the statements
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable
     */
    public function execute(array $writes, array $errors) : Generator{
        if($writes !== []){
            yield from $this->acquire();
            try{
                try{
                    $results = yield from $this->runner->runBatch(array_map(
                        static fn(PendingWrite $write) : CompiledQuery => $write->query,
                        $writes
                    ));
                    foreach($writes as $index => $write){
                        try{
                            ($write->onSuccess)($results[$index]);
                        }catch(Throwable $e){
                            $errors[] = $e;
                        }
                    }
                }catch(Throwable $e){
                    if($this->isolateFailures && $e instanceof SqlException){
                        foreach($writes as $write){
                            yield from $this->runSeparately($write, $errors);
                        }
                    }else{
                        foreach($writes as $write){
                            ($write->onFailure)();
                        }
                        $errors[] = $e;
                    }
                }
            }finally{
                $this->release();
            }
        }
        if($errors !== []){
            throw $errors[0];
        }
    }

    /**
     * Runs one statement on its own. If it is rejected and can be split, the pieces are tried one by one.
     *
     * @param list<Throwable> $errors
     * @param-out list<Throwable> $errors
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function runSeparately(PendingWrite $write, array &$errors) : Generator{
        try{
            $result = yield from $this->runner->run($write->query);
        }catch(SqlException $failure){
            if($write->split === null){
                ($write->onFailure)();
                $errors[] = $failure;
                return;
            }
            foreach(($write->split)() as $part){
                yield from $this->runSeparately($part, $errors);
            }
            return;
        }
        try{
            ($write->onSuccess)($result);
        }catch(Throwable $inner){
            $errors[] = $inner;
        }
    }

    /**
     * Waits until no other flush or delete is running. Statements of different batches must not overtake each other,
     * because with several connections the later one could commit first.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    public function acquire() : Generator{
        if($this->locked){
            yield from Await::promise(function(Closure $resolve) : void{
                $this->waiters[] = $resolve;
            });
            return;
        }
        $this->locked = true;
    }

    /** Hands the lock to the next waiter, if any. */
    public function release() : void{
        $next = array_shift($this->waiters);
        if($next === null){
            $this->locked = false;
            return;
        }
        $next(null);
    }
}
