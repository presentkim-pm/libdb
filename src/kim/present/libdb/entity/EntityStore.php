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
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\Op;
use kim\present\libdb\expr\OrderBy;
use kim\present\libdb\query\DeleteQuery;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\QueryResult;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SqlException;
use LogicException;
use Throwable;
use WeakReference;

/**
 * The state shared by every {@link EntityRepository} of one entity class on one query runner: the entities with
 * unsaved changes, the entities waiting for their INSERT or DELETE and the identity map. It is not generic, so the
 * database can keep one per class.
 *
 * The store of a database owns the identity map of the class. The store of a transaction has no map of its own: it
 * uses the one of the database store (`$base`), so that a row is one object whoever loads it.
 *
 * Every write method registers its effect when it is CALLED and returns a generator that only waits for the result,
 * so that a forgotten `yield from` still writes with the tick flush. See entity-states.md for the states.
 *
 * @internal use {@link EntityRepository}
 */
final class EntityStore{
    /** @var array<int|string, WeakReference<Entity>> loaded entities by id, only in the owner store */
    private array $identity = [];
    private int $pruneAt = 256;
    /** @var array<int, Entity> entities with unsaved changes by spl_object_id, kept alive until flushed */
    private array $dirty = [];
    /** @var array<int, Entity> persisted entities that were not inserted yet */
    private array $pending = [];
    /** @var array<int, Entity> entities whose INSERT is on its way */
    private array $inserting = [];
    /** @var array<int, Entity> removed entities whose row is still to be deleted */
    private array $removals = [];
    private bool $closed = false;
    private ?EntityStatements $statements = null;
    /** Counts the hand-outs and saves, only in the owner store. See {@link stamp()}. */
    private int $sequence = 0;
    /** Up while the table is being created or altered. Only in the owner store. */
    private ?SchemaBarrier $schema = null;

    public function __construct(
        private readonly EntityMetadata $meta,
        private readonly EntityContext $context,
        private readonly ?EntityStore $base = null
    ){}

    /**
     * Runs a change of the table (creating it, adding columns) as a barrier: finders and writes of this class wait for
     * it, from any repository of the database.
     *
     * @template T
     *
     * @param Generator<mixed, mixed, mixed, T> $operation
     *
     * @return Generator<mixed, mixed, mixed, T>
     * @throws Throwable what the operation throws
     */
    public function schemaChange(Generator $operation) : Generator{
        $owner = $this->ownerStore();
        $owner->schema ??= new SchemaBarrier($this->context->lostHandler());
        return yield from $owner->schema->run($operation);
    }

    /** Whether the table of this class is being created or altered right now. */
    public function isSchemaBusy() : bool{
        return $this->schema?->isBusy() ?? false;
    }

    /**
     * Waits until the table of this class is no longer being created or altered, and throws the failure of that change.
     * Transactions do not wait: their body holds a connection that the change may be waiting for.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable
     */
    public function awaitSchema() : Generator{
        if($this->base === null && $this->schema !== null){
            yield from $this->schema->await();
        }
    }

    /**
     * Waits for the table change of this class, and reports its failure to the error handler instead of throwing it:
     * for flushes, which write the entities of every class and are not the ones who asked for the change.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    public function awaitSchemaQuietly() : Generator{
        try{
            yield from $this->awaitSchema();
        }catch(Throwable $e){
            $this->context->lostHandler()($e);
        }
    }

    public function getMetadata() : EntityMetadata{
        return $this->meta;
    }

    public function getContext() : EntityContext{
        return $this->context;
    }

    public function getRunner() : QueryRunner{
        return $this->context->getRunner();
    }

    public function isClosed() : bool{
        return $this->closed;
    }

    /** The store of the database that owns the identity map this store works with. */
    public function ownerStore() : self{
        return $this->base ?? $this;
    }

    /** Whether something is waiting that the tick flush sends. */
    public function hasPending() : bool{
        return $this->dirty !== [] || $this->pending !== [] || $this->removals !== [];
    }

    /**
     * Counts the entities that wait to be written, for {@link \kim\present\libdb\Database::getStats()}.
     *
     * @return array{int, int} entities with unsaved changes, entities waiting for an INSERT or DELETE (or on their way)
     */
    public function countStates() : array{
        $dirty = 0;
        foreach($this->dirty as $entity){
            $state = EntityLink::state($entity);
            if($state !== null && !$state->isDetached() && $state->hasUnsavedChanges()){
                ++$dirty;
            }
        }
        return [$dirty, count($this->pending) + count($this->inserting) + count($this->removals)];
    }

    /**
     * Describes the entities that were not written yet.
     *
     * @return list<array{Entity, string}> the entities and their descriptions
     */
    public function describePending() : array{
        $list = [];
        foreach([$this->pending, $this->inserting, $this->dirty, $this->removals] as $queue){
            foreach($queue as $entity){
                $state = EntityLink::state($entity);
                if($queue === $this->dirty && ($state === null || !$state->hasUnsavedChanges())){
                    continue;
                }
                $list[] = [$entity, $this->describe($entity)];
            }
        }
        return $list;
    }

    /**
     * Ends the store. The store of a database detaches its entities: they can still be read, but not changed. The
     * store of a transaction only forgets its queues, the context gives the entities back.
     */
    public function close() : void{
        $this->closed = true;
        foreach($this->pending as $entity){
            EntityLink::unqueue($entity);
        }
        foreach($this->inserting as $entity){
            EntityLink::unqueue($entity);
        }
        if($this->base === null){
            foreach($this->identity as $reference){
                $entity = $reference->get();
                if($entity !== null){
                    EntityLink::state($entity)?->detach("closed");
                }
            }
            $this->identity = [];
        }
        $this->dirty = [];
        $this->pending = [];
        $this->inserting = [];
        $this->removals = [];
    }

    /** Remembers that the entity may have changes, and schedules a flush. */
    public function markDirty(Entity $entity) : void{
        if($this->closed){
            return;
        }
        $this->dirty[spl_object_id($entity)] = $entity;
        $this->context->notifyDirty();
    }

    /** Puts an entity whose write failed for a temporary reason back into the queue. The retry is scheduled by the flush. */
    public function requeue(Entity $entity) : void{
        if(!$this->closed){
            $this->dirty[spl_object_id($entity)] = $entity;
        }
    }

    /** Lets go of an entity that a transaction takes: it is no longer waiting for a flush of this store. */
    public function release(Entity $entity) : void{
        unset($this->dirty[spl_object_id($entity)]);
    }

    /**
     * Queues a new entity for INSERT.
     *
     * @throws LogicException if the entity is already stored or queued, a property is not set, or the transaction of
     *                        this store has finished
     * @throws DatabaseClosedException if the database is closed
     */
    public function persist(Entity $entity) : void{
        $this->assertOpen();
        if($entity::class !== $this->meta->entityClass){
            throw new LogicException("This repository stores " . $this->meta->entityClass . ", not " . $entity::class);
        }
        $queuedIn = EntityLink::queuedIn($entity);
        if($queuedIn !== null && $queuedIn !== $this){
            throw new LogicException(
                $entity::class . " is already persisted by another repository or transaction: one object cannot be stored twice"
            );
        }
        if(EntityLink::state($entity) !== null || $queuedIn !== null){
            throw new LogicException($entity::class . " is already persisted");
        }
        foreach($this->meta->properties as $property){
            if(!$property->autoIncrement && !$property->isInitialized($entity)){
                throw new LogicException(
                    $entity::class . "::$" . $property->name . " must be set before the entity is persisted"
                );
            }
        }
        EntityLink::clearFailure($entity);
        $this->pending[spl_object_id($entity)] = $entity;
        EntityLink::queue($entity, $this);
        $this->context->notifyDirty();
    }

    /**
     * Creates a plain entity without running its constructor and sets the properties of the criteria on it.
     *
     * @param array<string, mixed> $criteria property name => value
     *
     * @throws InvalidArgumentException if a property is unknown, or a criterion is a list or does not fit
     */
    public function newEntity(array $criteria) : Entity{
        $entity = $this->meta->instantiate();
        foreach($this->coerceCriteria($criteria) as $name => $value){
            if(is_array($value)){
                throw new InvalidArgumentException(
                    "A list cannot be the value of " . $name . " of a new " . $this->meta->entityClass
                );
            }
            $this->meta->properties[$name]->initialize($entity, $value);
        }
        return $entity;
    }

    /** A SELECT of every column. It runs without waiting for the entity writes, the finders do that themselves. */
    public function query() : SelectQuery{
        return new SelectQuery($this->context->getRunner(), $this->meta->table, $this->meta->table->getColumns());
    }

    /**
     * Whether a repository manages the entity: it is queued for INSERT, being inserted, or stored, and not detached.
     */
    public function isManaged(Entity $entity) : bool{
        $queuedIn = EntityLink::queuedIn($entity);
        if($queuedIn !== null){
            return $queuedIn->ownerStore() === $this->ownerStore();
        }
        return $this->isPersisted($entity);
    }

    /** Whether the entity is stored in the database of this repository (its row exists) and not detached. */
    public function isPersisted(Entity $entity) : bool{
        $state = EntityLink::state($entity);
        return $state !== null && !$state->isDetached() && $state->getStore()->ownerStore() === $this->ownerStore();
    }

    /**
     * Runs a SELECT of every column of the table that the caller built, and turns the rows into entities.
     *
     * @return Generator<mixed, mixed, mixed, list<Entity>>
     * @throws SqlException
     */
    public function fetchEntities(SelectQuery $query) : Generator{
        if($this->base !== null){
            $query->forUpdate();
        }
        $compiled = $query->compile();
        yield from $this->awaitSchema();
        yield from $this->context->syncForRead();
        $result = yield from $this->getRunner()->run($compiled);
        return $this->hydrate($result->rows, $this->base !== null);
    }

    /**
     * @return Generator<mixed, mixed, mixed, Entity|null>
     * @throws SqlException
     * @throws InvalidArgumentException if the id has the wrong type
     */
    public function findById(int|string $id, bool $fresh = false) : Generator{
        $this->checkId($id);
        $inTransaction = $this->base !== null;
        $entity = $this->existing($id);
        if($entity !== null && !$inTransaction && !$fresh && !$this->isStale($entity)){
            return $this->handOut($entity);
        }
        yield from $this->awaitSchema();
        yield from $this->context->syncForRead();
        if(!$inTransaction && !$fresh){
            $entity = $this->existing($id);
            if($entity !== null && !$this->isStale($entity)){
                return $this->handOut($entity);
            }
        }
        $result = yield from $this->getRunner()->run($this->statements()->selectById($id, $inTransaction));
        $found = $this->hydrate($result->rows, true)[0] ?? null;
        if($found === null && $entity !== null){
            // the row is gone: another server deleted it
            $state = EntityLink::state($entity);
            if($state !== null && !$state->isDetached() && !$state->hasUnsavedChanges()){
                $this->forget($entity, $state, "its row was deleted");
            }
        }
        return $found;
    }

    /**
     * @param array<string, mixed>  $criteria
     * @param array<string, string> $orderBy
     *
     * @return Generator<mixed, mixed, mixed, list<Entity>>
     * @throws SqlException
     * @throws InvalidArgumentException
     */
    public function find(array $criteria, array $orderBy, ?int $limit, int $offset) : Generator{
        $query = $this->query();
        $where = $this->buildWhere($this->coerceCriteria($criteria));
        if($where !== null){
            $query->where($where);
        }
        $query->orderBy(...$this->buildOrder($orderBy));
        if($limit !== null || $offset > 0){
            $query->limit($limit ?? PHP_INT_MAX, $offset);
        }
        return yield from $this->fetchEntities($query);
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException
     * @throws InvalidArgumentException
     */
    public function count(array $criteria) : Generator{
        $query = $this->query();
        $where = $this->buildWhere($this->coerceCriteria($criteria));
        if($where !== null){
            $query->where($where);
        }
        yield from $this->awaitSchema();
        yield from $this->context->syncForRead();
        return yield from $query->count();
    }

    /**
     * Counts the rows of a query that the caller built, after the entity writes were sent.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException
     */
    public function countQuery(SelectQuery $query) : Generator{
        yield from $this->awaitSchema();
        yield from $this->context->syncForRead();
        return yield from $query->count();
    }

    /**
     * Sends the changes, the new entities and the removals of this store, in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable the first failure, naming the entities that were not written
     */
    public function flush() : Generator{
        yield from $this->awaitSchema();
        yield from $this->context->run(
            fn(FlushReport $report) : array => [
                ...$this->collectInserts($report, null),
                ...$this->collectUpdates($report, null),
                ...$this->collectRemovals($report, null)
            ]
        );
    }

    /**
     * Queues a new entity and waits until it is inserted.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws LogicException see {@link persist()}
     * @throws DatabaseClosedException if the database is closed
     * @throws EntityFlushException if the INSERT fails
     */
    public function add(Entity $entity) : Generator{
        $this->persist($entity);
        return $this->awaitWritten($entity, true);
    }

    /**
     * Sends the pending changes of one entity, or inserts it if it is new or queued, and waits for the result. An
     * entity whose INSERT is on its way is saved after the INSERT finished, and one that a running transaction uses
     * after that transaction ended. If the failure is temporary, the entity stays queued (or unsaved) and is retried
     * later: the thrown error says so.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws LogicException if the entity does not belong to this store, or this is called from the body of a
     *                        transaction for an entity that another transaction uses
     * @throws DatabaseClosedException if the database is closed
     * @throws EntityFlushException if the write fails
     * @throws StaleEntityException if the row has another version
     */
    public function save(Entity $entity) : Generator{
        $blocker = $this->blockingTransaction($entity);
        if($blocker !== null){
            return $this->afterTransaction($blocker, function() use ($entity) : Generator{
                return $this->save($entity);
            });
        }
        if(EntityLink::state($entity) === null && EntityLink::queuedIn($entity) === null){
            $this->persist($entity);
        }else{
            $state = $this->known($entity);
            if($state !== null){
                $state->marked = $this->stamp();
            }
        }
        return $this->awaitWritten($entity, true);
    }

    /**
     * Removes the entity: it is detached now, and its row is deleted by the next flush (a queued entity is only
     * dropped from the queue). An entity whose INSERT is on its way is deleted after the INSERT finished.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws LogicException if the entity does not belong to this store
     * @throws DatabaseClosedException if the database is closed
     * @throws EntityFlushException if the DELETE fails for good
     */
    public function remove(Entity $entity) : Generator{
        $blocker = $this->blockingTransaction($entity);
        if($blocker !== null){
            return $this->afterTransaction($blocker, function() use ($entity) : Generator{
                return $this->remove($entity);
            });
        }
        $state = $this->known($entity);
        $key = spl_object_id($entity);
        if($state === null && isset($this->pending[$key])){
            unset($this->pending[$key]);
            EntityLink::unqueue($entity);
            return $this->awaitWritten($entity, false);
        }
        $this->removals[$key] = $entity;
        if($state !== null){
            $this->context->removed($entity);
            $this->forget($entity, $state, "removed");
        }
        return $this->awaitWritten($entity, false);
    }

    /**
     * Waits until the writes of one entity were sent: its INSERT, UPDATE and DELETE, if they are still queued.
     *
     * @param bool $mustExist whether the entity must exist afterwards: its INSERT may have failed meanwhile
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable
     */
    private function awaitWritten(Entity $entity, bool $mustExist) : Generator{
        $only = [spl_object_id($entity) => $entity];
        yield from $this->awaitSchema();
        yield from $this->context->run(
            fn(FlushReport $report) : array => [
                ...$this->collectInserts($report, $only),
                ...$this->collectUpdates($report, $only),
                ...$this->collectRemovals($report, $only)
            ]
        );
        if($mustExist && EntityLink::state($entity) === null && EntityLink::queuedIn($entity) === null){
            $cause = EntityLink::failure($entity);
            $description = $this->describe($entity);
            throw new EntityFlushException(
                "Could not save every entity (1 dropped: " . $description . "). Its INSERT failed"
                . ($cause === null ? "" : ": " . $cause->getMessage()),
                [[$entity, $description]],
                [],
                [],
                [],
                [],
                $cause
            );
        }
    }

    /**
     * The context of the running transaction that uses the entity, when this is the database store: the entity
     * belongs to the database again when that transaction has ended.
     */
    private function blockingTransaction(Entity $entity) : ?EntityContext{
        if($this->base !== null){
            return null;
        }
        $state = EntityLink::state($entity);
        if($state === null || $state->isDetached()){
            return null;
        }
        $current = $state->getStore();
        if($current === $this || $current->ownerStore() !== $this->ownerStore() || $current->getContext()->hasEnded()){
            return null;
        }
        return $current->getContext();
    }

    /**
     * Waits for the transaction to end, then runs the write again.
     *
     * @param Closure():Generator<mixed, mixed, mixed, mixed> $again
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws LogicException if called from the body of a transaction, which would wait for itself
     */
    private function afterTransaction(EntityContext $transaction, Closure $again) : Generator{
        $this->context->assertMayWaitForTransaction();
        yield from $transaction->awaitEnd();
        yield from $again();
    }

    /**
     * Reloads the values of the row and drops the unsaved changes. The entity is detached if the row is gone.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity is not stored in this store
     */
    public function refresh(Entity $entity) : Generator{
        while(($blocker = $this->blockingTransaction($entity)) !== null){
            $this->context->assertMayWaitForTransaction();
            yield from $blocker->awaitEnd();
        }
        $this->known($entity);
        if(isset($this->inserting[spl_object_id($entity)])){
            yield from $this->context->awaitIdle();
        }
        $state = $this->known($entity)
            ?? throw new LogicException($entity::class . " is not stored yet, there is nothing to refresh");
        $id = $state->getValue($this->meta->id->name);
        if(!is_int($id) && !is_string($id)){
            throw new LogicException($entity::class . " has no usable id");
        }
        yield from $this->awaitSchema();
        $raw = yield from $this->context->locked(function(FlushReport $report) use ($id) : Generator{
            $result = yield from $this->getRunner()->run($this->statements()->selectById($id, $this->base !== null));
            return $result->rows[0] ?? null;
        });
        if($state->isDetached()){
            return;
        }
        if($raw === null){
            $this->forget($entity, $state, "its row was deleted");
            return;
        }
        $this->release($entity);
        $state->reset($this->valuesOf($raw));
        $state->marked = $this->stamp();
        EntityLink::load($entity);
    }

    /**
     * Deletes the rows that match the criteria, and detaches the loaded entities that match. The matching entities
     * are detached and the work is started when this is called; the generator waits for the result.
     *
     * @param array<string, mixed> $criteria
     *
     * @return Generator<mixed, mixed, mixed, int> the number of deleted rows
     * @throws InvalidArgumentException if there is no criterion or one does not fit
     * @throws LogicException if a matching entity is used by a running transaction
     * @throws DatabaseClosedException if the database is closed
     * @throws SqlException if the DELETE is rejected
     */
    public function deleteBy(array $criteria) : Generator{
        $this->assertOpen();
        if($criteria === []){
            throw new InvalidArgumentException(
                "deleteBy() needs at least one criterion, to delete every " . $this->meta->entityClass . " remove them one by one"
            );
        }
        $coerced = $this->coerceCriteria($criteria);
        $where = $this->buildWhere($coerced) ?? throw new LogicException("The criteria produced no condition");
        $this->context->assertMayLock();
        $statement = (new DeleteQuery($this->context->getRunner(), $this->meta->table))->where($where)->compile();

        $matched = [];
        foreach($this->ownerStore()->identity as $reference){
            $entity = $reference->get();
            $state = $entity === null ? null : EntityLink::state($entity);
            if($entity !== null && $state !== null && !$state->isDetached() && self::matches($state, $coerced)){
                $matched[] = [$entity, $this->known($entity) ?? $state];
            }
        }
        foreach($matched as [$entity, $state]){
            $this->context->removed($entity);
            $this->forget($entity, $state, "removed");
        }
        foreach($this->pending as $key => $entity){
            if($this->plainMatches($entity, $coerced)){
                unset($this->pending[$key]);
                EntityLink::unqueue($entity);
            }
        }
        // what was queued before the call is written before the DELETE, what is queued after it is not
        $before = $this->pending + $this->dirty;
        $operation = new EagerOperation($this->runDelete($statement, $matched, $before), $this->context->lostHandler());
        return $this->awaitCount($operation);
    }

    /**
     * @return Generator<mixed, mixed, mixed, int>
     */
    private function awaitCount(EagerOperation $operation) : Generator{
        $affected = yield from $operation->wait();
        return is_int($affected) ? $affected : 0;
    }

    /**
     * @param list<array{Entity, EntityState}> $matched the entities that were detached for the DELETE
     * @param array<int, Entity>               $before  the queued entities that are written before it
     *
     * @return Generator<mixed, mixed, mixed, int>
     */
    private function runDelete(CompiledQuery $statement, array $matched, array $before) : Generator{
        $report = new FlushReport();
        yield from $this->awaitSchema();
        yield from $this->context->acquire();
        try{
            yield from $this->context->sendWrites(
                [...$this->collectInserts($report, $before), ...$this->collectUpdates($report, $before)],
                $report
            );
            try{
                $result = yield from $this->getRunner()->run($statement);
            }catch(Throwable $e){
                foreach($matched as [$entity, $state]){
                    $this->undoRemoval($entity, $state);
                }
                throw $e;
            }
        }finally{
            $this->context->release();
        }
        // a failure of another entity's write is not the failure of this DELETE: it goes to the error handler
        $other = $report->toThrowable();
        if($other !== null){
            ($this->context->lostHandler())($other);
        }
        return $result->affectedRows;
    }

    /**
     * Drops the entity from the identity map and detaches it, so that the memory can be reclaimed. The next load of
     * its row creates a new object. Returns false, and changes nothing, when a finder handed the entity out again
     * after it was loaded or saved last: somebody uses it.
     *
     * @param bool $force drop unsent changes and evict even with a write in flight
     *
     * @throws LogicException if the entity has unsaved changes or a write in flight (and is not forced), is not
     *                        stored by this store, or this is a transaction
     * @throws DatabaseClosedException if the database is closed
     */
    public function evict(Entity $entity, bool $force = false) : bool{
        if($this->base !== null){
            throw new LogicException("evict() changes the loaded objects of the database: call it on \$db->entities(), not in a transaction");
        }
        $state = $this->known($entity)
            ?? throw new LogicException($entity::class . " is not stored yet: flush it first, or remove it");
        if($force){
            $state->discardChanges();
        }else{
            if($state->hasUnsavedChanges() || $state->isInFlight()){
                throw new LogicException(
                    $entity::class . " has unsaved changes or a write in flight: save() it first, or evict it with force"
                );
            }
            if($state->handedOut > $state->marked){
                return false;
            }
        }
        $this->forget($entity, $state, "evicted");
        return true;
    }

    /**
     * Drops the changes that were not sent: the entity shows what the database holds again.
     *
     * @throws LogicException if the entity is not stored by this store
     * @throws DatabaseClosedException if the database is closed
     */
    public function discardChanges(Entity $entity) : void{
        $state = $this->known($entity)
            ?? throw new LogicException($entity::class . " is not stored yet: there is nothing to discard");
        $state->discardChanges();
        $this->release($entity);
    }

    /** Makes the next finder that meets the entity read its row again. */
    public function invalidate(Entity $entity) : void{
        $state = $this->known($entity)
            ?? throw new LogicException($entity::class . " is not stored yet: there is nothing to invalidate");
        $state->invalidate();
    }

    /** Makes the next finder that meets any loaded entity of this class read its row again. */
    public function invalidateAll() : void{
        foreach($this->ownerStore()->identity as $reference){
            $entity = $reference->get();
            if($entity !== null){
                EntityLink::state($entity)?->invalidate();
            }
        }
    }

    /**
     * Builds the INSERT statements of the queued entities.
     *
     * @param array<int, Entity>|null $only only these entities, if they are queued
     *
     * @return list<PendingWrite>
     */
    public function collectInserts(FlushReport $report, ?array $only) : array{
        $queue = $this->take($this->pending, $only);
        $groups = [];
        foreach($queue as $key => $entity){
            try{
                [$values, $generated] = $this->readInsertValues($entity);
            }catch(Throwable $e){
                EntityLink::unqueue($entity);
                EntityLink::fail($entity, $e);
                $report->dropped($entity, $this->describe($entity), $e);
                continue;
            }
            $this->inserting[$key] = $entity;
            $names = array_keys($values);
            $groupKey = ($generated ? "g:" : "e:") . implode("\0", $names);
            $groups[$groupKey] ??= ["names" => $names, "generated" => $generated, "entities" => [], "values" => []];
            $groups[$groupKey]["entities"][] = $entity;
            $groups[$groupKey]["values"][] = $values;
        }

        $statements = $this->statements();
        $multiRowGenerated = $this->getRunner()->getDialect()->getType() === DialectType::SQLITE;
        $writes = [];
        foreach($groups as $group){
            $names = $group["names"];
            $generated = $group["generated"];
            if($names === [] || ($generated && !$multiRowGenerated)){
                // MySQL may skip ids inside one multi-row INSERT (auto_increment_increment, lock modes), so entities
                // that need a generated id get a statement each. They still travel in one batch.
                foreach($group["entities"] as $index => $entity){
                    $writes[] = $this->insertWrite(
                        $statements->insertOne($group["values"][$index]),
                        [$entity],
                        [$group["values"][$index]],
                        $generated,
                        null
                    );
                }
                continue;
            }
            $offset = 0;
            foreach($statements->insertMany($names, $group["values"]) as [$query, $rows]){
                $chunkEntities = array_slice($group["entities"], $offset, $rows);
                $chunkValues = array_slice($group["values"], $offset, $rows);
                $offset += $rows;
                // if one row is rejected, the others get their own statements, so that they can still go in
                $split = $rows < 2 ? null : function() use ($chunkEntities, $chunkValues, $generated, $statements) : array{
                    $parts = [];
                    foreach($chunkEntities as $index => $entity){
                        $parts[] = $this->insertWrite(
                            $statements->insertOne($chunkValues[$index]),
                            [$entity],
                            [$chunkValues[$index]],
                            $generated,
                            null
                        );
                    }
                    return $parts;
                };
                $writes[] = $this->insertWrite($query, $chunkEntities, $chunkValues, $generated, $split);
            }
        }
        return $writes;
    }

    /**
     * Builds the UPDATE statements of the entities with changes: one per entity with only the changed columns, or one
     * for several entities that changed the same columns when the context groups updates.
     *
     * @param array<int, Entity>|null $only only these entities, if they have changes
     *
     * @return list<PendingWrite>
     */
    public function collectUpdates(FlushReport $report, ?array $only) : array{
        $queue = $this->take($this->dirty, $only);
        $statements = $this->statements();
        $idName = $this->meta->id->name;
        $groups = [];
        foreach($queue as $entity){
            $state = EntityLink::state($entity);
            if($state === null || $state->isDetached() || $state->getStore() !== $this){
                // detached, or in the hands of another store now (a transaction took it): not ours to write
                continue;
            }
            try{
                $taken = $state->takeChanges();
            }catch(Throwable $e){
                // the array cannot be encoded: it goes back to what the database holds
                $state->discardChanges();
                $report->reverted($entity, $this->describe($entity), $e);
                continue;
            }
            if($taken->isEmpty()){
                continue;
            }
            $id = $state->getValue($idName);
            if(!is_int($id) && !is_string($id)){
                throw new LogicException($this->meta->entityClass . " has no usable id");
            }
            $bound = $statements->sortChanges($taken->bound($this->meta));
            $groups[implode(",", array_keys($bound))][] = [$entity, $state, $taken, $bound, $id];
        }

        $writes = [];
        foreach($groups as $key => $items){
            $chunks = $this->context->isGroupingUpdates() && $statements->canGroup(array_keys($items[0][3]))
                ? array_chunk($items, $statements->updateGroupSize(count($items[0][3])))
                : [];
            if($chunks === []){
                foreach($items as $item){
                    $writes[] = $this->updateWrite([$item], $statements->update($item[3], $item[4], $key, $item[2]->version));
                }
                continue;
            }
            foreach($chunks as $chunk){
                if(count($chunk) === 1){
                    $writes[] = $this->updateWrite($chunk, $statements->update($chunk[0][3], $chunk[0][4], $key));
                    continue;
                }
                $rows = [];
                foreach($chunk as [, , , $bound, $id]){
                    $rows[] = [$id, $bound];
                }
                $writes[] = $this->updateWrite($chunk, $statements->updateMany(array_keys($chunk[0][3]), $rows));
            }
        }
        return $writes;
    }

    /**
     * Builds the DELETE statements of the removed entities.
     *
     * @param array<int, Entity>|null $only only these entities, if they are waiting for their DELETE
     *
     * @return list<PendingWrite>
     */
    public function collectRemovals(FlushReport $report, ?array $only) : array{
        $queue = $this->take($this->removals, $only);
        $statements = $this->statements();
        $writes = [];
        foreach($queue as $key => $entity){
            $state = EntityLink::state($entity);
            $id = $state?->getValue($this->meta->id->name);
            if($state === null || (!is_int($id) && !is_string($id))){
                // it never reached the database
                continue;
            }
            $writes[] = new PendingWrite(
                $statements->delete($id),
                static function(QueryResult $result, FlushReport $report) : void{
                },
                function(WriteFailure $kind, Throwable $error, FlushReport $report) use ($key, $entity, $state) : void{
                    if($kind === WriteFailure::TRANSIENT && !$this->closed){
                        $this->removals[$key] = $entity;
                        $report->queued($entity, $this->describe($entity), $error);
                        return;
                    }
                    if($kind !== WriteFailure::UNKNOWN){
                        // the row is still there: the entity lives on
                        $this->undoRemoval($entity, $state);
                    }
                    $report->dropped(
                        $entity,
                        $this->describe($entity) . ($kind === WriteFailure::UNKNOWN ? " (it may have been deleted)" : ""),
                        $error
                    );
                }
            );
        }
        return $writes;
    }

    /**
     * @param list<array{Entity, EntityState, TakenChanges, array<string, mixed>, int|string}> $items entity, state,
     *        what was taken, the values to bind and the id
     */
    private function updateWrite(array $items, CompiledQuery $query) : PendingWrite{
        return new PendingWrite(
            $query,
            function(QueryResult $result, FlushReport $report) use ($items) : void{
                $single = count($items) === 1;
                $suspects = $result->affectedRows < count($items) ? $items : [];
                foreach($items as [$entity, $state, $taken]){
                    if($single && $result->affectedRows === 0 && $taken->version !== null){
                        // nothing was written: the row has another version, or it is gone
                        $state->unmatched($taken);
                    }elseif($state->succeeded($taken)){
                        // a transaction wrote a newer value while this statement waited for its turn
                        $state->getStore()->markDirty($entity);
                    }
                }
                if($suspects !== []){
                    $report->after(function() use ($suspects, $report) : Generator{
                        return $this->verifyRows($suspects, $report);
                    });
                }
            },
            function(WriteFailure $kind, Throwable $error, FlushReport $report) use ($items) : void{
                foreach($items as [$entity, $state, $taken]){
                    $this->updateFailed($entity, $state, $taken, $kind, $error, $report);
                }
            }
        );
    }

    private function updateFailed(
        Entity $entity,
        EntityState $state,
        TakenChanges $taken,
        WriteFailure $kind,
        Throwable $error,
        FlushReport $report
    ) : void{
        // counters and versions are not idempotent: an unknown outcome cannot be repeated
        $guarded = $this->meta->hasCounters || $this->meta->version !== null;
        $permanent = $kind === WriteFailure::PERMANENT || ($kind === WriteFailure::UNKNOWN && $guarded);
        if($permanent){
            $state->failedForGood($taken);
        }else{
            $state->failedTemporarily($taken);
        }
        $reason = $state->getDetachedReason();
        if($reason !== null){
            if($reason !== "removed" && $reason !== "closed"){
                $report->dropped(
                    $entity,
                    $this->describe($entity) . " (its change was lost: it was " . $reason . " before the write finished)",
                    $error
                );
            }
            return;
        }
        if($permanent){
            $report->reverted($entity, $this->describe($entity), $error);
            return;
        }
        $store = $state->getStore();
        $store->requeue($entity);
        $report->queued($entity, $this->describe($entity), $error);
    }

    /**
     * Looks up the rows of entities whose UPDATE matched fewer rows than expected: an entity whose row is gone is
     * detached, one whose row has another version is reloaded.
     *
     * @param list<array{Entity, EntityState, TakenChanges, array<string, mixed>, int|string}> $suspects
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function verifyRows(array $suspects, FlushReport $report) : Generator{
        $ids = [];
        foreach($suspects as [, , , , $id]){
            $ids[] = $id;
        }
        $statements = $this->statements();
        $idAlias = $this->meta->aliases[$this->meta->id->name];
        $idType = $this->meta->id->column->getType();
        $rows = [];
        // several lookups if the ids do not fit the parameters of one statement (999 on SQLite before 3.32)
        foreach(array_chunk(array_values(array_unique($ids)), $statements->lookupSize()) as $chunk){
            $result = yield from $this->getRunner()->run($statements->selectByIds($chunk));
            foreach($result->rows as $raw){
                $rowId = $idType->fromDatabase($raw[$idAlias] ?? null);
                if(is_int($rowId) || is_string($rowId)){
                    $rows[$rowId] = $raw;
                }
            }
        }
        foreach($suspects as [$entity, $state, , , $id]){
            if($state->isDetached()){
                continue;
            }
            $raw = $rows[$id] ?? null;
            $description = $this->describe($entity);
            if($raw === null){
                $this->forget($entity, $state, "its row was deleted");
                $report->missing(
                    $entity,
                    $description,
                    new EntityRowMissingException($description . " was not written: its row does not exist any more")
                );
            }elseif($this->meta->version !== null){
                $state->reset($this->valuesOf($raw));
                $report->stale(
                    $entity,
                    $description,
                    new StaleEntityException(
                        $description . " was changed by someone else: its change was not written and it was reloaded",
                        $entity
                    )
                );
            }
        }
    }

    /**
     * Removes the entities from a queue and returns them, all of them or only some.
     *
     * @param array<int, Entity>      $queue
     * @param array<int, Entity>|null $only
     *
     * @return array<int, Entity>
     */
    private function take(array &$queue, ?array $only) : array{
        if($only === null){
            $taken = $queue;
            $queue = [];
            return $taken;
        }
        $taken = [];
        foreach($only as $key => $_){
            if(isset($queue[$key])){
                $taken[$key] = $queue[$key];
                unset($queue[$key]);
            }
        }
        return $taken;
    }

    /**
     * @return array{array<string, mixed>, bool} the values to insert by property name, and whether the id is generated
     * @throws LogicException if a property is not set
     */
    private function readInsertValues(Entity $entity) : array{
        $values = [];
        $generated = false;
        foreach($this->meta->properties as $name => $property){
            if($property->isInitialized($entity)){
                $values[$name] = $property->read($entity);
            }elseif($property->autoIncrement){
                $generated = true;
            }else{
                throw new LogicException($entity::class . "::$" . $name . " must be set before the entity is inserted");
            }
        }
        return [$values, $generated];
    }

    /**
     * @param list<Entity>                         $entities the entities of the statement, in row order
     * @param list<array<string, mixed>>           $sent     the values of each entity that the statement inserts
     * @param (Closure() : list<PendingWrite>)|null $split   statements that insert the entities one by one
     */
    private function insertWrite(
        CompiledQuery $query,
        array $entities,
        array $sent,
        bool $generated,
        ?Closure $split
    ) : PendingWrite{
        return new PendingWrite(
            $query,
            function(QueryResult $result, FlushReport $report) use ($entities, $sent, $generated) : void{
                $this->finishInsert($entities, $sent, $generated, $result);
            },
            function(WriteFailure $kind, Throwable $error, FlushReport $report) use ($entities) : void{
                foreach($entities as $entity){
                    $key = spl_object_id($entity);
                    unset($this->inserting[$key]);
                    if($kind === WriteFailure::TRANSIENT && !$this->closed){
                        $this->pending[$key] = $entity;
                        $report->queued($entity, $this->describe($entity), $error);
                        continue;
                    }
                    EntityLink::unqueue($entity);
                    EntityLink::fail($entity, $error);
                    $report->dropped(
                        $entity,
                        $this->describe($entity) . ($kind === WriteFailure::UNKNOWN ? " (it may have been inserted)" : ""),
                        $error
                    );
                }
            },
            $split
        );
    }

    /**
     * Makes the inserted entities managed. With a generated id, a multi-row INSERT is expected to have given
     * consecutive ids that end with the reported one (SQLite), or a single row the reported one (MySQL).
     *
     * @param list<Entity>               $entities
     * @param list<array<string, mixed>> $sent
     *
     * @throws LogicException
     */
    private function finishInsert(array $entities, array $sent, bool $generated, QueryResult $result) : void{
        $idName = $this->meta->id->name;
        $first = 0;
        $error = null;
        if($generated){
            if($result->insertId === null){
                foreach($entities as $entity){
                    unset($this->inserting[spl_object_id($entity)]);
                    EntityLink::unqueue($entity);
                }
                throw new LogicException(
                    "The database reported no generated id for " . $this->meta->entityClass . ", so "
                    . implode(", ", array_map($this->describe(...), $entities)) . " could not be tracked"
                );
            }
            $first = $result->insertId - count($entities) + 1;
            if($result->affectedRows !== count($entities)){
                $error = new LogicException(
                    "Inserted " . $result->affectedRows . " rows of " . $this->meta->entityClass
                    . " instead of " . count($entities)
                );
            }
        }
        // every entity is managed even if one of them cannot be: the rows exist now
        foreach($entities as $index => $entity){
            unset($this->inserting[spl_object_id($entity)]);
            try{
                $values = $sent[$index];
                if($generated){
                    $values[$idName] = $first + $index;
                }
                $this->adopt($entity, $values);
            }catch(Throwable $e){
                $error ??= $e;
            }
        }
        if($error !== null){
            throw $error;
        }
    }

    /**
     * Makes a plain entity managed with the values that were inserted. Changes made to it while the INSERT was on its
     * way are kept as unsaved changes. An entity that was removed meanwhile is detached at once; its DELETE follows.
     *
     * @param array<string, mixed> $values
     */
    private function adopt(Entity $entity, array $values) : void{
        $current = [];
        foreach($this->meta->properties as $name => $property){
            if(!$property->isId && $property->isInitialized($entity)){
                $current[$name] = $property->read($entity);
            }
        }
        $this->manage($entity, $values);
        $state = EntityLink::state($entity);
        if($state === null){
            return;
        }
        if(isset($this->removals[spl_object_id($entity)])){
            $this->forget($entity, $state, "removed");
            return;
        }
        foreach($current as $name => $value){
            if($value !== ($values[$name] ?? null)){
                $state->forceChange($name, $value);
                $this->markDirty($entity);
            }
        }
    }

    /**
     * Creates the entity of a row that is not loaded yet.
     *
     * @param array<string, mixed> $values every persisted property by name, including the id
     */
    private function load(array $values) : Entity{
        $entity = $this->meta->instantiate();
        $this->manage($entity, $values);
        $state = EntityLink::state($entity);
        if($state !== null){
            $state->marked = $state->handedOut = $this->stamp();
        }
        EntityLink::load($entity);
        return $entity;
    }

    /**
     * Takes over the persisted properties of an entity: they are unset, so PHP calls the magic methods of
     * {@link Entity} for them, and their values live in the {@link EntityState}.
     *
     * @param array<string, mixed> $values every persisted property by name, including the id
     */
    private function manage(Entity $entity, array $values) : void{
        $id = $values[$this->meta->id->name] ?? null;
        if(!is_int($id) && !is_string($id)){
            throw new LogicException($this->meta->entityClass . " has no usable id");
        }
        foreach($this->meta->properties as $name => $property){
            if(!$property->readonly){
                unset($entity->$name);
            }elseif(!$property->isInitialized($entity)){
                $property->initialize($entity, $values[$name] ?? null);
            }
        }
        $state = new EntityState($this, $this->meta, $values);
        EntityLink::attach($entity, $state);
        EntityLink::unqueue($entity);

        $owner = $this->ownerStore();
        $existing = ($owner->identity[$id] ?? null)?->get();
        if($existing !== null && $existing !== $entity){
            // another object of the same row (it was loaded while this entity was being inserted): the entity that the
            // caller holds wins, the other one can only be read from now on
            EntityLink::state($existing)?->detach("replaced by another object of the same row");
        }
        if(count($owner->identity) >= $owner->pruneAt){
            $owner->identity = array_filter(
                $owner->identity,
                static fn(WeakReference $reference) : bool => $reference->get() !== null
            );
            $owner->pruneAt = max(256, count($owner->identity) * 2);
        }
        $owner->identity[$id] = WeakReference::create($entity);
        $this->context->created($entity, $state, $this);
    }

    /**
     * Turns the rows of a SELECT of every column into entities, reusing the entities that are already loaded.
     *
     * @param list<array<string, int|float|string|null>> $rows
     * @param bool                                      $merge whether the row replaces the values of a loaded entity
     *                                                         that have no unsent change (a transaction, `fresh`)
     *
     * @return list<Entity>
     */
    public function hydrate(array $rows, bool $merge) : array{
        $idType = $this->meta->id->column->getType();
        $idAlias = $this->meta->aliases[$this->meta->id->name];
        $entities = [];
        foreach($rows as $raw){
            $entity = $this->existing($idType->fromDatabase($raw[$idAlias] ?? null));
            $state = $entity === null ? null : EntityLink::state($entity);
            if($entity === null){
                $entity = $this->load($this->valuesOf($raw));
            }elseif($state !== null){
                if($merge || $state->isStale()){
                    $state->merge($this->valuesOf($raw));
                }
                $state->handedOut = $this->stamp();
            }
            $entities[] = $entity;
        }
        return $entities;
    }

    /**
     * @param array<string, int|float|string|null> $raw a row of a SELECT of every column
     *
     * @return array<string, mixed> property name => value
     */
    private function valuesOf(array $raw) : array{
        $values = [];
        foreach($this->meta->properties as $name => $property){
            $values[$name] = $property->column->getType()->fromDatabase($raw[$this->meta->aliases[$name]] ?? null);
        }
        return $values;
    }

    /**
     * Returns the entity of the id if there is one in memory: a loaded one, or one whose INSERT is on its way. A
     * transaction takes the loaded entity for its duration.
     *
     * @throws LogicException in a transaction, if the database has the entity queued or is inserting it
     */
    private function existing(mixed $id) : ?Entity{
        if(!is_int($id) && !is_string($id)){
            throw new LogicException("The row of " . $this->meta->entityClass . " has no usable id");
        }
        $owner = $this->ownerStore();
        $entity = ($owner->identity[$id] ?? null)?->get();
        $state = $entity === null ? null : EntityLink::state($entity);
        if($entity !== null && $state !== null && !$state->isDetached()){
            if($this->base !== null){
                $this->context->enlist($entity, $state, $this);
            }
            return $entity;
        }
        $idProperty = $this->meta->id;
        if($this->base !== null){
            // not visible in the database yet, and an object that the database has queued cannot be taken over
            foreach([$owner->pending, $owner->inserting] as $queued){
                foreach($queued as $candidate){
                    if($idProperty->isInitialized($candidate) && $idProperty->read($candidate) === $id){
                        throw new LogicException(
                            $this->meta->entityClass . " " . $id . " is queued or being inserted by the database and not "
                            . "visible to this transaction: await \$repo->save() before the transaction starts"
                        );
                    }
                }
            }
        }
        // the row of an entity that is being inserted is visible before the INSERT is finished: that entity is the object
        foreach($this->inserting as $candidate){
            if($idProperty->isInitialized($candidate) && $idProperty->read($candidate) === $id){
                return $candidate;
            }
        }
        return null;
    }

    private function isStale(Entity $entity) : bool{
        return EntityLink::state($entity)?->isStale() ?? false;
    }

    /** Notes that a finder gave the entity to its caller. */
    private function handOut(Entity $entity) : Entity{
        $state = EntityLink::state($entity);
        if($state !== null){
            $state->handedOut = $this->stamp();
        }
        return $entity;
    }

    /** Numbers the hand-outs and saves of the entities of this class, so that an evict can tell what came after what. */
    private function stamp() : int{
        return ++$this->ownerStore()->sequence;
    }

    /**
     * Removes the entity from the identity map and detaches it.
     */
    public function forget(Entity $entity, EntityState $state, string $reason) : void{
        $owner = $this->ownerStore();
        $id = $state->getValue($this->meta->id->name);
        if(is_int($id) || is_string($id)){
            $current = ($owner->identity[$id] ?? null)?->get();
            if($current === $entity){
                unset($owner->identity[$id]);
            }
        }
        $key = spl_object_id($entity);
        unset($this->dirty[$key], $owner->dirty[$key]);
        $state->detach($reason);
    }

    /**
     * Puts an entity that a failed or rolled back removal had detached back: it is writable and in the identity map
     * again. If another object was loaded for the row meanwhile, that one is detached: the entity that somebody
     * holds with its unsaved changes wins.
     */
    public function undoRemoval(Entity $entity, EntityState $state) : void{
        $state->reattach();
        $id = $state->getValue($this->meta->id->name);
        $owner = $this->ownerStore();
        if($state->isDetached() || $owner->closed){
            return;
        }
        if(is_int($id) || is_string($id)){
            $current = ($owner->identity[$id] ?? null)?->get();
            if($current !== null && $current !== $entity){
                $other = EntityLink::state($current);
                if($other !== null){
                    $owner->release($current);
                    $other->detach("replaced by another object of the same row");
                }
            }
            $owner->identity[$id] = WeakReference::create($entity);
        }
        if($state->hasUnsavedChanges()){
            $state->getStore()->markDirty($entity);
        }
    }

    /**
     * A committed transaction removed the entity: an object that was loaded for the same row meanwhile (it saw the
     * row before the commit) is a ghost now.
     */
    public function dropGhost(Entity $entity, EntityState $state) : void{
        $id = $state->getValue($this->meta->id->name);
        if(!is_int($id) && !is_string($id)){
            return;
        }
        $owner = $this->ownerStore();
        $current = ($owner->identity[$id] ?? null)?->get();
        if($current !== null && $current !== $entity){
            $other = EntityLink::state($current);
            if($other !== null){
                $this->forget($current, $other, "its row was deleted");
            }
        }
    }

    /**
     * Checks that the entity belongs to this store and returns its state, or null for an entity that is queued or
     * being inserted. A transaction takes over an entity of the database that it did not load itself.
     *
     * @throws LogicException
     */
    private function known(Entity $entity) : ?EntityState{
        $this->assertOpen();
        $state = EntityLink::state($entity);
        if($state === null){
            if(EntityLink::queuedIn($entity) !== $this){
                throw new LogicException($entity::class . " is not stored by this repository");
            }
            return null;
        }
        if($state->getDetachedReason() === "closed"){
            throw new DatabaseClosedException("The database is closed");
        }
        if($state->isDetached()){
            throw new LogicException($entity::class . " is detached (" . $state->getDetachedReason() . ")");
        }
        $current = $state->getStore();
        if($current === $this){
            return $state;
        }
        if($current->ownerStore() !== $this->ownerStore()){
            throw new LogicException($entity::class . " is not stored by this repository");
        }
        if($this->base === null){
            throw new LogicException($entity::class . " is in use by a running transaction: use it through the transaction");
        }
        $this->context->enlist($entity, $state, $this);
        return $state;
    }

    private function assertOpen() : void{
        if($this->closed){
            throw $this->context->endedException();
        }
    }

    private function checkId(int|string $id) : void{
        $expected = match($this->meta->id->kind){
            PropertyKind::INT => is_int($id),
            PropertyKind::STRING => is_string($id),
            default => true
        };
        if(!$expected){
            throw new InvalidArgumentException(
                "The id of " . $this->meta->entityClass . " is " . ($this->meta->id->kind === PropertyKind::INT ? "an int" : "a string")
                . ", " . get_debug_type($id) . " given"
            );
        }
    }

    private function statements() : EntityStatements{
        $owner = $this->ownerStore();
        return $owner->statements ??= new EntityStatements($owner->meta, $owner->context->getRunner());
    }

    /**
     * Describes an entity for an error message: its class and the first properties.
     */
    private function describe(Entity $entity) : string{
        $state = EntityLink::state($entity);
        $parts = [];
        foreach($this->meta->properties as $name => $property){
            if(count($parts) >= 3){
                break;
            }
            if($state !== null){
                $value = $state->getValue($name);
            }elseif($property->isInitialized($entity)){
                $value = $property->read($entity);
            }else{
                continue;
            }
            $text = match(true){
                $value === null => "null",
                is_bool($value) => $value ? "true" : "false",
                is_int($value), is_float($value) => (string) $value,
                is_string($value) => json_encode(mb_strimwidth($value, 0, 24, "..."), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                $value instanceof \BackedEnum => (string) $value->value,
                default => null
            };
            if($text !== null){
                $parts[] = $name . "=" . $text;
            }
        }
        $class = strrchr($entity::class, "\\");
        return ($class === false ? $entity::class : substr($class, 1)) . "{" . implode(", ", $parts) . "}";
    }

    /**
     * Checks the criteria and converts their values like an assignment would.
     *
     * @param array<string, mixed> $criteria property name => value. null means IS NULL, a list means IN
     *
     * @return array<string, mixed> the same keys; a list stays a list
     * @throws InvalidArgumentException
     */
    private function coerceCriteria(array $criteria) : array{
        $coerced = [];
        foreach($criteria as $name => $value){
            $property = $this->meta->properties[$name] ?? throw new InvalidArgumentException(
                $this->meta->entityClass . " has no persisted property " . $name
                . " (known: " . implode(", ", array_keys($this->meta->properties)) . ")"
            );
            if($property->isJson()){
                throw new InvalidArgumentException("Cannot filter by the array property " . $name);
            }
            $name = (string) $name;
            if(is_array($value)){
                $coerced[$name] = array_values(array_map(
                    fn(mixed $item) : mixed => $property->coerce($item, $this->meta->entityClass),
                    $value
                ));
            }else{
                $coerced[$name] = $property->coerce($value, $this->meta->entityClass);
            }
        }
        return $coerced;
    }

    /**
     * @param array<string, mixed> $coerced see {@link coerceCriteria()}
     */
    private static function matches(EntityState $state, array $coerced) : bool{
        foreach($coerced as $name => $expected){
            $value = $state->getValue($name);
            if(is_array($expected) ? !in_array($value, $expected, true) : $value !== $expected){
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $coerced see {@link coerceCriteria()}
     */
    private function plainMatches(Entity $entity, array $coerced) : bool{
        foreach($coerced as $name => $expected){
            $property = $this->meta->properties[$name];
            if(!$property->isInitialized($entity)){
                return false;
            }
            $value = $property->read($entity);
            if(is_array($expected) ? !in_array($value, $expected, true) : $value !== $expected){
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $coerced see {@link coerceCriteria()}
     *
     * @return Expression<bool>|null
     */
    private function buildWhere(array $coerced) : ?Expression{
        $conditions = [];
        foreach($coerced as $name => $value){
            $column = $this->meta->properties[$name]->column;
            if(is_array($value)){
                $conditions[] = $column->inList(array_values($value));
            }elseif($value === null){
                $conditions[] = $column->isNull();
            }else{
                $conditions[] = $column->eq($value);
            }
        }
        return match(count($conditions)){
            0 => null,
            1 => $conditions[0],
            default => Op::and(...$conditions)
        };
    }

    /**
     * @param array<string, string> $orderBy property name => "ASC" or "DESC"
     *
     * @return list<OrderBy>
     * @throws InvalidArgumentException
     */
    private function buildOrder(array $orderBy) : array{
        $terms = [];
        foreach($orderBy as $name => $direction){
            $property = $this->meta->properties[$name] ?? throw new InvalidArgumentException(
                $this->meta->entityClass . " has no persisted property " . $name
            );
            $terms[] = match(strtoupper($direction)){
                "ASC" => $property->column->asc(),
                "DESC" => $property->column->desc(),
                default => throw new InvalidArgumentException(
                    "The direction of " . $name . " must be ASC or DESC, got " . $direction
                )
            };
        }
        return $terms;
    }
}
