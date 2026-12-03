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
use kim\present\libdb\DialectType;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\Op;
use kim\present\libdb\expr\OrderBy;
use kim\present\libdb\query\DeleteQuery;
use kim\present\libdb\query\ResultRow;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\QueryResult;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SqlException;
use LogicException;
use Throwable;
use WeakReference;

/**
 * The state shared by every {@link EntityRepository} of one entity class on one query runner: the entities with
 * unsaved changes and the entities waiting for their INSERT. It is not generic, so the database can keep one per class.
 *
 * The store of a database owns the identity map of the class. The store of a transaction has no map of its own: it
 * uses the one of the database store (`$base`), so that a row is one object whoever loads it.
 *
 * @internal use {@link EntityRepository}
 */
final class EntityStore{
    /** @var array<int|string, WeakReference<Entity>> loaded entities by id, only in the owner store */
    private array $identity = [];
    private int $pruneAt = 256;
    /** @var array<int, Entity> entities with unsaved changes by spl_object_id, kept alive until flushed */
    private array $dirty = [];
    /** @var array<int, Entity> entities whose UPDATE was rejected: kept unsaved, sent again by an explicit flush only */
    private array $stuck = [];
    /** @var array<int, Entity> persisted entities that were not inserted yet */
    private array $pending = [];
    /** @var array<int, Entity> entities whose INSERT is on its way */
    private array $inserting = [];
    private bool $closed = false;
    private ?EntityStatements $statements = null;

    public function __construct(
        private readonly EntityMetadata $meta,
        private readonly EntityContext $context,
        private readonly ?EntityStore $base = null
    ){}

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

    /** Whether something is waiting that the flush of the tick sends. */
    public function hasPending() : bool{
        return $this->dirty !== [] || $this->pending !== [];
    }

    /**
     * Describes the entities that were not written yet.
     *
     * @return list<string>
     */
    public function describePending() : array{
        $list = [];
        foreach([$this->pending, $this->inserting, $this->dirty, $this->stuck] as $queue){
            foreach($queue as $entity){
                $list[] = $this->describe($entity);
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
        $this->stuck = [];
        $this->pending = [];
        $this->inserting = [];
    }

    /** Remembers that the entity may have changes, and schedules a flush. */
    public function markDirty(Entity $entity) : void{
        if($this->closed){
            return;
        }
        $this->dirty[spl_object_id($entity)] = $entity;
        $this->context->notifyDirty();
    }

    /** Lets go of an entity that a transaction takes: it is no longer waiting for a flush of this store. */
    public function release(Entity $entity) : void{
        $key = spl_object_id($entity);
        unset($this->dirty[$key], $this->stuck[$key]);
    }

    /**
     * Queues a new entity for INSERT.
     *
     * @throws LogicException if the entity is already stored or queued, a property is not set, or the store is closed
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

    /** A SELECT of every column for {@link EntityRepository::query()}: it sees the writes made before it runs. */
    public function syncedQuery() : SelectQuery{
        return new SelectQuery(new SyncingRunner($this->context), $this->meta->table, $this->meta->table->getColumns());
    }

    /** Whether the entity is stored in the database of this repository and not detached. */
    public function isStored(Entity $entity) : bool{
        $state = EntityLink::state($entity);
        return $state !== null && !$state->isDetached() && $state->getStore()->ownerStore() === $this->ownerStore();
    }

    /**
     * Turns rows of {@link EntityRepository::query()} into entities, reusing the entities that are already loaded.
     *
     * @param list<ResultRow> $rows rows that selected every column of the table
     *
     * @return list<Entity>
     * @throws InvalidArgumentException if a row lacks a column
     */
    public function hydrateRows(array $rows) : array{
        $entities = [];
        foreach($rows as $row){
            $id = $row->get($this->meta->id->column);
            $entity = $this->existing($id);
            if($entity === null){
                $values = [];
                foreach($this->meta->properties as $name => $property){
                    $values[$name] = $row->get($property->column);
                }
                $entity = $this->load($values);
            }
            $entities[] = $entity;
        }
        return $entities;
    }

    /**
     * Turns the rows of {@link query()}, as the database returned them, into entities.
     *
     * @param list<array<string, int|float|string|null>> $rows
     *
     * @return list<Entity>
     */
    public function hydrateRaw(array $rows) : array{
        $aliases = $this->meta->aliases;
        $idType = $this->meta->id->column->getType();
        $idAlias = $aliases[$this->meta->id->name];
        $entities = [];
        foreach($rows as $raw){
            $entity = $this->existing($idType->fromDatabase($raw[$idAlias] ?? null));
            if($entity === null){
                $values = [];
                foreach($this->meta->properties as $name => $property){
                    $values[$name] = $property->column->getType()->fromDatabase($raw[$aliases[$name]] ?? null);
                }
                $entity = $this->load($values);
            }
            $entities[] = $entity;
        }
        return $entities;
    }

    /**
     * @return Generator<mixed, mixed, mixed, Entity|null>
     * @throws SqlException
     * @throws InvalidArgumentException if the id has the wrong type
     */
    public function findById(int|string $id) : Generator{
        $this->checkId($id);
        $entity = $this->existing($id);
        if($entity !== null){
            return $entity;
        }
        yield from $this->context->syncForRead();
        $entity = $this->existing($id);
        if($entity !== null){
            return $entity;
        }
        $result = yield from $this->getRunner()->run($this->statements()->selectById($id));
        return $this->hydrateRaw($result->rows)[0] ?? null;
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
        $compiled = $query->compile();
        yield from $this->context->syncForRead();
        $result = yield from $this->getRunner()->run($compiled);
        return $this->hydrateRaw($result->rows);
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
        yield from $this->context->syncForRead();
        return yield from $query->count();
    }

    /**
     * Sends the changes and the new entities of this store, in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable the first failure, naming the entities that were not written
     */
    public function flush() : Generator{
        yield from $this->context->run(
            fn(FlushReport $report) : array => [
                ...$this->collectInserts($report, null),
                ...$this->collectUpdates($report, null, true)
            ]
        );
    }

    /**
     * Sends the changes of one entity, or inserts it if it is queued, and waits for the result. An entity whose INSERT
     * is on its way is saved after the INSERT finished, and one that a running transaction uses after that
     * transaction ended. If the failure is temporary, the entity stays queued (or unsaved) and is retried later: the
     * thrown error says so.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable
     * @throws LogicException if the entity does not belong to this store, or this is called from the body of a
     *                        transaction for an entity that another transaction uses
     */
    public function save(Entity $entity) : Generator{
        yield from $this->awaitTransactionOf($entity);
        $this->known($entity);
        yield from $this->context->run(
            fn(FlushReport $report) : array => [
                ...$this->collectInserts($report, $entity),
                ...$this->collectUpdates($report, $entity, true)
            ]
        );
    }

    /**
     * Waits until the transaction that uses the entity has ended, if there is one: from then on the database owns it
     * again. A transaction store enlists the entity instead of waiting.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws LogicException if called from the body of a transaction, which would wait for itself
     */
    private function awaitTransactionOf(Entity $entity) : Generator{
        if($this->base !== null){
            return;
        }
        while(true){
            $state = EntityLink::state($entity);
            if($state === null || $state->isDetached()){
                return;
            }
            $current = $state->getStore();
            if($current === $this || $current->ownerStore() !== $this->ownerStore() || $current->getContext()->hasEnded()){
                return;
            }
            $this->context->assertMayWaitForTransaction();
            yield from $current->getContext()->awaitEnd();
        }
    }

    /**
     * Deletes the row now and detaches the entity. A queued entity is only dropped from the queue. An entity whose
     * INSERT is on its way is deleted after the INSERT finished.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity does not belong to this store
     */
    public function remove(Entity $entity) : Generator{
        yield from $this->awaitTransactionOf($entity);
        $this->known($entity);
        $key = spl_object_id($entity);
        if(isset($this->pending[$key])){
            unset($this->pending[$key]);
            EntityLink::unqueue($entity);
            return;
        }
        if(isset($this->inserting[$key])){
            yield from $this->context->awaitIdle();
        }
        $state = $this->known($entity) ?? throw new LogicException(
            $entity::class . " was not stored: its INSERT failed, so there is nothing to remove"
        );
        $id = $state->getValue($this->meta->id->name);
        yield from $this->context->locked(function(FlushReport $report) use ($id) : Generator{
            yield from (new DeleteQuery($this->context->getRunner(), $this->meta->table))
                ->where($this->meta->id->column->eq($id))
                ->execute();
        });
        $this->context->removed($entity);
        $this->forget($entity, $state, "removed");
    }

    /**
     * Reloads the values of the row and drops the unsaved changes. The entity is detached if the row is gone.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity is not stored in this store
     */
    public function refresh(Entity $entity) : Generator{
        yield from $this->awaitTransactionOf($entity);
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
        $raw = yield from $this->context->locked(function(FlushReport $report) use ($id) : Generator{
            $result = yield from $this->getRunner()->run($this->statements()->selectById($id));
            return $result->rows[0] ?? null;
        });
        if($state->isDetached()){
            return;
        }
        if($raw === null){
            $this->forget($entity, $state, "its row was deleted");
            return;
        }
        $aliases = $this->meta->aliases;
        $values = [];
        foreach($this->meta->properties as $name => $property){
            $values[$name] = $property->column->getType()->fromDatabase($raw[$aliases[$name]] ?? null);
        }
        $this->release($entity);
        $state->reset($values);
        EntityLink::load($entity);
    }

    /**
     * Deletes the rows that match the criteria, and detaches the loaded entities that match.
     *
     * @param array<string, mixed> $criteria
     *
     * @return Generator<mixed, mixed, mixed, int> the number of deleted rows
     * @throws SqlException
     * @throws InvalidArgumentException if there is no criterion or one does not fit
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
        $query = (new DeleteQuery($this->context->getRunner(), $this->meta->table))->where($where);
        $affected = yield from $this->context->locked(function(FlushReport $report) use ($query) : Generator{
            // what waits for its INSERT or UPDATE is written first, so that the DELETE sees it
            yield from $this->context->sendWrites($this->context->collectAll($report, false), $report);
            return yield from $query->execute();
        });
        $owner = $this->ownerStore();
        foreach($owner->identity as $reference){
            $entity = $reference->get();
            $state = $entity === null ? null : EntityLink::state($entity);
            if($entity !== null && $state !== null && !$state->isDetached() && self::matches($state, $coerced)){
                $this->forget($entity, $state, "removed");
            }
        }
        return $affected;
    }

    /**
     * Drops the entity from the identity map and detaches it, so that the memory can be reclaimed. The next load of
     * its row creates a new object.
     *
     * @throws LogicException if the entity has unsaved changes or is not stored by this store
     */
    public function evict(Entity $entity) : void{
        $state = $this->known($entity)
            ?? throw new LogicException($entity::class . " is not stored yet: flush it first, or remove it");
        $key = spl_object_id($entity);
        if(isset($this->dirty[$key]) || isset($this->stuck[$key])){
            if($state->hasUnsavedChanges()){
                throw new LogicException($entity::class . " has unsaved changes: save() or refresh() it before evicting it");
            }
        }
        $this->forget($entity, $state, "evicted");
    }

    /**
     * Builds the INSERT statements of the queued entities.
     *
     * @param Entity|null $only only this entity, if it is queued
     *
     * @return list<PendingWrite>
     */
    public function collectInserts(FlushReport $report, ?Entity $only) : array{
        $queue = $this->take($this->pending, $only);
        $groups = [];
        foreach($queue as $key => $entity){
            try{
                [$values, $generated] = $this->readInsertValues($entity);
            }catch(Throwable $e){
                EntityLink::unqueue($entity);
                $report->dropped($this->describe($entity), $e);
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
     * @param Entity|null $only         only this entity, if it has changes
     * @param bool        $includeStuck whether entities whose last UPDATE was rejected are tried again
     *
     * @return list<PendingWrite>
     */
    public function collectUpdates(FlushReport $report, ?Entity $only, bool $includeStuck) : array{
        $queue = $this->take($this->dirty, $only);
        if($includeStuck || $only !== null){
            $queue += $this->take($this->stuck, $only);
        }
        $statements = $this->statements();
        $idName = $this->meta->id->name;
        $groups = [];
        foreach($queue as $key => $entity){
            $state = EntityLink::state($entity);
            if($state === null || $state->isDetached()){
                continue;
            }
            try{
                $changes = $state->takeChanges();
            }catch(Throwable $e){
                $this->stuck[$key] = $entity;
                $report->retained($this->describe($entity), $e);
                continue;
            }
            if($changes === []){
                continue;
            }
            $id = $state->getValue($idName);
            if(!is_int($id) && !is_string($id)){
                throw new LogicException($this->meta->entityClass . " has no usable id");
            }
            $changes = $statements->sortChanges($changes);
            $groups[implode(",", array_keys($changes))][] = [$entity, $state, $changes, $id, $state->lastTake()];
        }

        $writes = [];
        foreach($groups as $key => $items){
            $chunks = $this->context->isGroupingUpdates() && $statements->canGroup(array_keys($items[0][2]))
                ? array_chunk($items, EntityStatements::UPDATE_GROUP)
                : [];
            if($chunks === []){
                foreach($items as $item){
                    $writes[] = $this->updateWrite([$item], $statements->update($item[2], $item[3], $key));
                }
                continue;
            }
            foreach($chunks as $chunk){
                if(count($chunk) === 1){
                    $writes[] = $this->updateWrite($chunk, $statements->update($chunk[0][2], $chunk[0][3], $key));
                    continue;
                }
                $rows = [];
                foreach($chunk as [, , $changes, $id]){
                    $rows[] = [$id, $changes];
                }
                $writes[] = $this->updateWrite($chunk, $statements->updateMany(array_keys($chunk[0][2]), $rows));
            }
        }
        return $writes;
    }

    /**
     * @param list<array{Entity, EntityState, array<string, mixed>, int|string, int}> $items entity, state, changes, id and
     *                                                                                       the write number of the take
     */
    private function updateWrite(array $items, CompiledQuery $query) : PendingWrite{
        return new PendingWrite(
            $query,
            function(QueryResult $result) use ($items) : void{
                // a transaction may have taken the entity and written a newer value while this statement was waiting
                // for its turn: if it ran later, it put the older value back, so the current one is sent again
                foreach($items as [$entity, $state, $changes, , $take]){
                    if($state->remarkOverwritten(array_keys($changes), $take)){
                        $state->getStore()->markDirty($entity);
                    }
                }
            },
            function(WriteFailure $kind, Throwable $error, FlushReport $report) use ($items) : void{
                foreach($items as [$entity, $state, $changes]){
                    // the entity stays dirty: the values were not written
                    $state->restoreChanges(array_keys($changes));
                    if($this->closed || $state->isDetached()){
                        continue;
                    }
                    $key = spl_object_id($entity);
                    if($kind === WriteFailure::PERMANENT){
                        // repeating it would fail the same way, so only an explicit flush or save tries again
                        $this->stuck[$key] = $entity;
                        $report->retained($this->describe($entity), $error);
                    }else{
                        $this->dirty[$key] = $entity;
                        $report->queued($this->describe($entity), $error);
                    }
                }
            }
        );
    }

    /**
     * Removes the entities from a queue and returns them, all of them or only one.
     *
     * @param array<int, Entity> $queue
     *
     * @return array<int, Entity>
     */
    private function take(array &$queue, ?Entity $only) : array{
        if($only === null){
            $taken = $queue;
            $queue = [];
            return $taken;
        }
        $key = spl_object_id($only);
        if(!isset($queue[$key])){
            return [];
        }
        unset($queue[$key]);
        return [$key => $only];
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
            function(QueryResult $result) use ($entities, $sent, $generated) : void{
                $this->finishInsert($entities, $sent, $generated, $result);
            },
            function(WriteFailure $kind, Throwable $error, FlushReport $report) use ($entities) : void{
                foreach($entities as $entity){
                    $key = spl_object_id($entity);
                    unset($this->inserting[$key]);
                    if($kind === WriteFailure::TRANSIENT && !$this->closed){
                        $this->pending[$key] = $entity;
                        $report->queued($this->describe($entity), $error);
                        continue;
                    }
                    EntityLink::unqueue($entity);
                    $report->dropped(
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
     * way are kept as unsaved changes.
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
        foreach($current as $name => $value){
            if($state !== null && $value !== ($values[$name] ?? null)){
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
     * Returns the entity of the id if there is one in memory: a loaded one, or one whose INSERT is on its way.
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
        // the row of an entity that is being inserted is visible before the INSERT is finished: that entity is the object
        $idProperty = $this->meta->id;
        foreach([$owner->inserting, $this->inserting] as $inserting){
            foreach($inserting as $candidate){
                if($idProperty->isInitialized($candidate) && $idProperty->read($candidate) === $id){
                    return $candidate;
                }
            }
        }
        return null;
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
        unset($this->dirty[$key], $this->stuck[$key], $owner->dirty[$key], $owner->stuck[$key]);
        $state->detach($reason);
    }

    /** Puts an entity that a rolled back transaction had removed back into the identity map. */
    public function restoreIdentity(Entity $entity, EntityState $state) : void{
        $id = $state->getValue($this->meta->id->name);
        if(is_int($id) || is_string($id)){
            $current = ($this->identity[$id] ?? null)?->get();
            if($current === null){
                $this->identity[$id] = WeakReference::create($entity);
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
        if($state->isDetached()){
            throw new LogicException($entity::class . " is detached (removed, evicted or its database is closed)");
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
            throw new LogicException($this->context->getEndedMessage());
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
