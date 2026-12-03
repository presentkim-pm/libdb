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
use InvalidArgumentException;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DialectType;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SqlException;
use LogicException;
use SOFe\AwaitGenerator\Await;
use Throwable;

/**
 * The entity stores of one query runner (a database, or one transaction), the lock that keeps their batches in order
 * and the rules for a failed flush.
 *
 * A transaction has its own context, built with the context of the database as `$parent`: both share one identity
 * map, so the same row is the same object everywhere, and the transaction takes the entities it touches for its
 * duration.
 *
 * @internal
 */
final class EntityContext{
    /** Ticks until the first retry of a failed flush. */
    private const int RETRY_TICKS = 20;
    /** The longest wait between two retries: 5 seconds. New changes are sent sooner, see {@link FlushScheduler}. */
    private const int RETRY_MAX_TICKS = 100;

    /** @var array<class-string<Entity>, EntityStore> */
    private array $stores = [];
    private bool $locked = false;
    /** @var list<Closure(mixed) : void> */
    private array $waiters = [];
    private bool $closed = false;
    private int $retryTicks = 0;
    private readonly bool $groupUpdates;
    /** @var array<int, TransactionRecord> the entities a transaction touched, by spl_object_id */
    private array $records = [];
    /** @var list<Closure(mixed) : void> */
    private array $endWaiters = [];

    /**
     * @param (Closure() : void)|null          $onDirty         called whenever there is something to flush, to schedule it
     * @param bool                             $isolateFailures whether the context is in charge of its failures: a
     *                                                          failed batch is retried statement by statement when the
     *                                                          database rejected it, and again later when the failure was
     *                                                          temporary. A transaction decides itself what a failure
     *                                                          means
     * @param EntityContext|null               $parent          the context of the database, for a transaction
     * @param (Closure(int) : void)|null       $onRetry         called with the delay in ticks when a flush should be
     *                                                          retried later
     * @param (Closure(Throwable) : void)|null $onError         receives failures of flushes that nobody awaits, the
     *                                                          flush that finders do before they read
     * @param bool|null                        $groupUpdates    whether updates of several entities that changed the same
     *                                                          columns share one statement. Null: on MySQL only
     * @param string                           $endedMessage    what to say when the context is used after it ended
     * @param (Closure() : void)|null          $lockGuard       called before the context waits for its lock: throws a
     *                                                          LogicException when waiting could never end, because
     *                                                          the caller is the body of a transaction that holds the
     *                                                          only connection
     * @param (Closure() : void)|null          $waitGuard       called before the context waits for a transaction to end:
     *                                                          throws when the caller is the body of a transaction
     */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly ?Closure $onDirty,
        private readonly bool $isolateFailures,
        private readonly ?EntityContext $parent = null,
        private readonly ?Closure $onRetry = null,
        private readonly ?Closure $onError = null,
        ?bool $groupUpdates = null,
        private readonly string $endedMessage = "The database is closed",
        private readonly ?Closure $lockGuard = null,
        private readonly ?Closure $waitGuard = null
    ){
        $this->groupUpdates = $groupUpdates ?? $runner->getDialect()->getType() === DialectType::MYSQL;
    }

    public function getRunner() : QueryRunner{
        return $this->runner;
    }

    /** What to say when the context is used after it ended. */
    public function getEndedMessage() : string{
        return $this->endedMessage;
    }

    public function isGroupingUpdates() : bool{
        return $this->groupUpdates;
    }

    /** Whether the last flush failed for a temporary reason and the next one has not succeeded yet. */
    public function isBackingOff() : bool{
        return $this->retryTicks > 0;
    }

    /** Whether the context has ended: a closed database, or a transaction that finished. */
    public function hasEnded() : bool{
        return $this->closed;
    }

    /**
     * Waits until the context has ended.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    public function awaitEnd() : Generator{
        if($this->closed){
            return;
        }
        yield from Await::promise(function(Closure $resolve) : void{
            $this->endWaiters[] = $resolve;
        });
    }

    /**
     * @throws LogicException if the caller is the body of a transaction: waiting for another transaction from there
     *                        could wait for the caller itself
     */
    public function assertMayWaitForTransaction() : void{
        if($this->waitGuard !== null){
            ($this->waitGuard)();
        }
    }

    /**
     * Returns the repository of an entity class.
     *
     * @template E of Entity
     *
     * @param class-string<E> $entityClass
     *
     * @return EntityRepository<E>
     * @throws InvalidArgumentException if the class is not an entity
     * @throws LogicException if the class cannot be mapped, or the transaction has finished
     * @throws DatabaseClosedException if the database is closed
     */
    public function repository(string $entityClass) : EntityRepository{
        if($this->closed){
            throw $this->endedException();
        }
        return new EntityRepository($this->storeOf($entityClass), $entityClass);
    }

    /**
     * @param class-string<Entity> $entityClass
     *
     * @throws InvalidArgumentException
     */
    public function storeOf(string $entityClass) : EntityStore{
        if(!is_subclass_of($entityClass, Entity::class)){
            throw new InvalidArgumentException($entityClass . " must extend " . Entity::class . " to be an entity");
        }
        return $this->stores[$entityClass] ??= new EntityStore(
            EntityMetadata::of($entityClass),
            $this,
            $this->parent?->storeOf($entityClass)
        );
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

    /**
     * Counts the entities that wait to be written, for {@link \kim\present\libdb\Database::getStats()}.
     *
     * @return array{int, int, int} entities with unsaved changes, new entities not inserted yet, entities whose last
     *                              UPDATE was rejected
     */
    public function countStates() : array{
        $counts = [0, 0, 0];
        foreach($this->stores as $store){
            [$dirty, $pending, $stuck] = $store->countStates();
            $counts[0] += $dirty;
            $counts[1] += $pending;
            $counts[2] += $stuck;
        }
        return $counts;
    }

    /** Whether a flush is running or something is waiting to be written. */
    public function hasQueuedWork() : bool{
        return $this->locked || $this->hasPending();
    }

    /**
     * Describes what is still waiting to be written, for the error of a database that closes before it could write it.
     *
     * @return list<array{Entity, string}> the entities and their descriptions
     */
    public function describePending() : array{
        $list = [];
        foreach($this->stores as $store){
            array_push($list, ...$store->describePending());
        }
        return $list;
    }

    /** Ends the context. A database context detaches every entity, a transaction gives them back. */
    public function close() : void{
        $this->closed = true;
        foreach($this->stores as $store){
            $store->close();
        }
    }

    /**
     * Sends the changes, the new entities and the removals of every store: INSERTs first, then UPDATEs, then DELETEs,
     * in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable the first failure, naming the entities that were not written
     */
    public function flush() : Generator{
        yield from $this->run(fn(FlushReport $report) : array => $this->collectAll($report));
    }

    /**
     * Waits for the flush that is in flight and sends what is waiting, so that a query sees the changes made before
     * it. Finders call this before they query. A failure is passed to the error handler of the context when it has
     * one, because the finder is not the one who wrote the entities; otherwise it is thrown.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable
     */
    public function syncForRead() : Generator{
        if(!$this->locked && !$this->hasPending()){
            return;
        }
        $report = new FlushReport();
        yield from $this->acquire();
        try{
            yield from $this->sendWrites($this->collectAll($report), $report);
        }finally{
            $this->release();
        }
        $this->deliver($report);
    }

    /**
     * Reports what went wrong in a flush that the caller did not ask for (a finder made it, or a DELETE sent the writes
     * before it): to the error handler of the context when it has one, because the caller is not the one who wrote
     * the entities; otherwise it is thrown.
     *
     * @throws Throwable
     */
    public function deliver(FlushReport $report) : void{
        $error = $report->toThrowable();
        if($error === null){
            return;
        }
        if($this->onError === null){
            throw $error;
        }
        ($this->onError)($error);
    }

    /**
     * The function that receives the failures nobody awaits: the one of this context, or of the database.
     *
     * @return (Closure(Throwable) : void)|null
     */
    private function errorHandler() : ?Closure{
        return $this->onError ?? $this->parent?->errorHandler();
    }

    /**
     * What to do with a failure that cannot be thrown to anybody: an operation that nobody awaited, or the code of a
     * coroutine that was resumed by a hand-over. It goes to the error handler, or to the PHP error log.
     *
     * @return Closure(Throwable) : void
     */
    public function lostHandler() : Closure{
        return function(Throwable $error) : void{
            $this->reportLost($error);
        };
    }

    private function reportLost(Throwable $error) : void{
        $handler = $this->errorHandler();
        if($handler !== null){
            $handler($error);
            return;
        }
        error_log("libdb: " . $error::class . ": " . $error->getMessage());
    }

    /**
     * Waits until no flush is in flight.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    public function awaitIdle() : Generator{
        if($this->locked){
            yield from $this->acquire();
            $this->release();
        }
    }

    /**
     * Takes the lock, collects the writes inside of it, sends them in one batch and releases the lock. Collecting
     * inside the lock means that inserts of a flush in flight are finished first.
     *
     * @param Closure(FlushReport) : list<PendingWrite> $collect
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable
     */
    public function run(Closure $collect) : Generator{
        $report = new FlushReport();
        yield from $this->acquire();
        try{
            yield from $this->sendWrites($collect($report), $report);
        }finally{
            $this->release();
        }
        $error = $report->toThrowable();
        if($error !== null){
            throw $error;
        }
    }

    /**
     * Runs a body while no flush is running and none can start.
     *
     * @template T
     *
     * @param Closure(FlushReport) : Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T>
     * @throws Throwable
     */
    public function locked(Closure $body) : Generator{
        $report = new FlushReport();
        yield from $this->acquire();
        try{
            $result = yield from $body($report);
        }finally{
            $this->release();
        }
        $error = $report->toThrowable();
        if($error !== null){
            throw $error;
        }
        return $result;
    }

    /**
     * Builds the statements of everything that is waiting in every store: INSERTs, then UPDATEs, then DELETEs.
     *
     * @return list<PendingWrite>
     */
    public function collectAll(FlushReport $report) : array{
        $writes = [];
        foreach($this->stores as $store){
            array_push($writes, ...$store->collectInserts($report, null));
        }
        foreach($this->stores as $store){
            array_push($writes, ...$store->collectUpdates($report, null));
        }
        foreach($this->stores as $store){
            array_push($writes, ...$store->collectRemovals($report, null));
        }
        return $writes;
    }

    /**
     * Sends the statements in one batch, and tells each write how it went. What failed is added to the report.
     * Must be called with the lock.
     *
     * @param list<PendingWrite> $writes
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    public function sendWrites(array $writes, FlushReport $report) : Generator{
        if($writes === []){
            return;
        }
        try{
            $results = yield from $this->runner->runBatch(array_map(
                static fn(PendingWrite $write) : CompiledQuery => $write->query,
                $writes
            ));
        }catch(Throwable $e){
            yield from $this->failed($writes, $e, $report);
            $this->afterFailure($report);
            return;
        }
        foreach($writes as $index => $write){
            try{
                ($write->onSuccess)($results[$index], $report);
            }catch(Throwable $e){
                $report->error($e);
            }
        }
        $this->retryTicks = 0;
        yield from $this->runFollowUps($report);
    }

    /**
     * Runs the checks that results asked for, such as looking up the rows of UPDATEs that matched nothing.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function runFollowUps(FlushReport $report) : Generator{
        foreach($report->takeFollowUps() as $followUp){
            try{
                yield from $followUp();
            }catch(Throwable $e){
                $report->error($e);
            }
        }
    }

    /**
     * @param list<PendingWrite> $writes
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function failed(array $writes, Throwable $e, FlushReport $report) : Generator{
        $kind = self::classify($e, $this->isolateFailures);
        if($kind !== WriteFailure::PERMANENT || !$this->isolateFailures || !$e instanceof SqlException){
            // a temporary failure is not split: every statement would wait for the same lock again
            foreach($writes as $write){
                ($write->onFailure)($kind, $e, $report);
            }
            return;
        }
        foreach($writes as $write){
            yield from $this->runSeparately($write, $report);
        }
        yield from $this->runFollowUps($report);
    }

    /**
     * Runs one statement on its own. If it is rejected and can be split, the pieces are tried one by one.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function runSeparately(PendingWrite $write, FlushReport $report) : Generator{
        try{
            $result = yield from $this->runner->run($write->query);
        }catch(SqlException $failure){
            $kind = self::classify($failure, true);
            if($kind === WriteFailure::PERMANENT && $write->split !== null){
                foreach(($write->split)() as $part){
                    yield from $this->runSeparately($part, $report);
                }
                return;
            }
            ($write->onFailure)($kind, $failure, $report);
            return;
        }
        try{
            ($write->onSuccess)($result, $report);
        }catch(Throwable $inner){
            $report->error($inner);
        }
    }

    private static function classify(Throwable $e, bool $retryable) : WriteFailure{
        if(!$e instanceof SqlException){
            // an error of the library or of its use (a misused API, a malformed answer) says nothing about the
            // entities: they are kept and sent again, never dropped or left stuck because of it
            return $retryable ? WriteFailure::TRANSIENT : WriteFailure::PERMANENT;
        }
        if($e->isOutcomeUnknown()){
            return WriteFailure::UNKNOWN;
        }
        return $retryable && $e->isTransient() ? WriteFailure::TRANSIENT : WriteFailure::PERMANENT;
    }

    private function afterFailure(FlushReport $report) : void{
        if(!$report->retry || $this->onRetry === null || $this->closed){
            return;
        }
        $this->retryTicks = $this->retryTicks === 0 ? self::RETRY_TICKS : min($this->retryTicks * 2, self::RETRY_MAX_TICKS);
        ($this->onRetry)($this->retryTicks);
    }

    /**
     * Waits until no other flush or delete is running. Statements of different batches must not overtake each other,
     * because with several connections the later one could commit first.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    public function acquire() : Generator{
        $this->assertMayLock();
        yield from $this->awaitSchemas();
        if($this->locked){
            yield from Await::promise(function(Closure $resolve) : void{
                $this->waiters[] = $resolve;
            });
            return;
        }
        $this->locked = true;
    }

    /**
     * Waits while a table of a class with waiting writes is being created or altered: the writes would hit a table
     * that is not ready. A failure of that change is reported to the error handler, the failed change is not the
     * business of whoever flushes. Not done in a transaction.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function awaitSchemas() : Generator{
        if($this->parent !== null){
            return;
        }
        do{
            $busy = null;
            foreach($this->stores as $store){
                if($store->isSchemaBusy() && $store->hasPending()){
                    $busy = $store;
                    break;
                }
            }
            if($busy !== null){
                yield from $busy->awaitSchemaQuietly();
            }
        }while($busy !== null);
    }

    /** Hands the lock to the next waiter, if any. What the waiter does with it is its own business. */
    public function release() : void{
        $next = array_shift($this->waiters);
        if($next === null){
            $this->locked = false;
            return;
        }
        $this->resume($next, null);
    }

    /**
     * Resumes another coroutine. It runs until its next suspension right here, and what it throws must not reach the
     * coroutine that is handing over, which would get the failure of a stranger and could skip its own cleanup.
     *
     * @param Closure(mixed) : void $resume
     */
    private function resume(Closure $resume, mixed $value) : void{
        try{
            $resume($value);
        }catch(Throwable $e){
            $this->reportLost($e);
        }
    }

    /**
     * Rejects waiting for the lock when the caller is the body of a transaction that holds the only connection.
     *
     * @throws LogicException
     */
    public function assertMayLock() : void{
        if($this->lockGuard !== null){
            ($this->lockGuard)();
        }
    }

    /** The error to throw when the context is used after it ended. */
    public function endedException() : Throwable{
        return $this->parent === null
            ? new DatabaseClosedException($this->endedMessage)
            : new LogicException($this->endedMessage);
    }

    /**
     * A transaction takes an entity that is stored in the database context: from now on its changes are written by the
     * transaction, and rolled back with it.
     *
     * @throws LogicException if another transaction has the entity
     */
    public function enlist(Entity $entity, EntityState $state, EntityStore $store) : void{
        $current = $state->getStore();
        if($current === $store){
            return;
        }
        $owner = $store->ownerStore();
        if($current !== $owner){
            throw new LogicException(
                $entity::class . " is used by another transaction that has not ended yet"
            );
        }
        $state->begin();
        $this->records[spl_object_id($entity)] = new TransactionRecord($entity, $state, $owner, false);
        $owner->release($entity);
        $state->bind($store);
        if($state->hasUnsavedChanges()){
            $store->markDirty($entity);
        }
    }

    /** Notes an entity that was loaded or inserted by the transaction. */
    public function created(Entity $entity, EntityState $state, EntityStore $store) : void{
        if($this->parent === null){
            return;
        }
        $this->records[spl_object_id($entity)] = new TransactionRecord($entity, $state, $store->ownerStore(), true);
    }

    /** Notes that the transaction removed an entity. */
    public function removed(Entity $entity) : void{
        if(isset($this->records[spl_object_id($entity)])){
            $this->records[spl_object_id($entity)]->removed = true;
        }
    }

    /**
     * Ends a transaction: the entities go back to the database context. When it was rolled back, the values they had
     * before the transaction are put back, entities that the transaction loaded or inserted are detached because the
     * database no longer agrees with them, and removed ones are alive again. The coroutines that wait for the end are
     * resumed by {@link resumeWaiters()}, after the connection was given back.
     */
    public function end(bool $committed) : void{
        $records = $this->records;
        $this->records = [];
        $this->close();
        foreach($records as $record){
            $record->finish($committed);
        }
    }

    /** Resumes the coroutines that wait for the transaction to end. Each of them is shielded from the others. */
    public function resumeWaiters() : void{
        $waiters = $this->endWaiters;
        $this->endWaiters = [];
        foreach($waiters as $resume){
            $this->resume($resume, null);
        }
    }
}
