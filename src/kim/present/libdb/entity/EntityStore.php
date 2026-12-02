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
use kim\present\libdb\query\BatchInsertQuery;
use kim\present\libdb\query\DeleteQuery;
use kim\present\libdb\query\InsertQuery;
use kim\present\libdb\query\InsertRow;
use kim\present\libdb\query\ResultRow;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\query\UpdateQuery;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SqlException;
use LogicException;
use Throwable;
use WeakReference;

/**
 * The state shared by every {@link EntityRepository} of one entity class on one query runner: the identity map, the
 * entities with unsaved changes and the entities waiting for their INSERT. It is not generic, so the database can keep
 * one per class.
 *
 * @internal use {@link EntityRepository}
 */
final class EntityStore{
    /** @var array<int|string, WeakReference<Entity>> loaded entities by id */
    private array $identity = [];
    private int $pruneAt = 256;
    /** @var array<int, Entity> entities with unsaved changes by spl_object_id, kept alive until flushed */
    private array $dirty = [];
    /** @var array<int, Entity> persisted entities that were not inserted yet */
    private array $pending = [];
    /** @var array<int, Entity> entities whose INSERT is on its way */
    private array $inserting = [];
    private bool $closed = false;

    public function __construct(
        private readonly EntityMetadata $meta,
        private readonly EntityContext $context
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

    public function hasPending() : bool{
        return $this->dirty !== [] || $this->pending !== [];
    }

    /** Detaches every entity: they can still be read, but not changed, saved or removed. */
    public function close() : void{
        $this->closed = true;
        foreach($this->identity as $reference){
            $reference->get()?->libdbState()?->detach();
        }
        $this->identity = [];
        $this->dirty = [];
        $this->pending = [];
    }

    /** Remembers that the entity may have changes, and schedules a flush. */
    public function markDirty(Entity $entity) : void{
        if($this->closed){
            return;
        }
        $this->dirty[spl_object_id($entity)] = $entity;
        $this->context->notifyDirty();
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
        $key = spl_object_id($entity);
        if($entity->libdbState() !== null || isset($this->pending[$key]) || isset($this->inserting[$key])){
            throw new LogicException($entity::class . " is already persisted");
        }
        foreach($this->meta->properties as $property){
            if(!$property->autoIncrement && !$property->isInitialized($entity)){
                throw new LogicException(
                    $entity::class . "::$" . $property->name . " must be set before the entity is persisted"
                );
            }
        }
        $this->pending[$key] = $entity;
        $this->context->notifyDirty();
    }

    /** A SELECT of every column, for {@link EntityRepository::query()}. */
    public function query() : SelectQuery{
        return new SelectQuery($this->context->getRunner(), $this->meta->table, $this->meta->table->getColumns());
    }

    /**
     * Turns rows into entities, reusing the entities that are already loaded.
     *
     * @param list<ResultRow> $rows rows that selected every column of the table
     *
     * @return list<Entity>
     * @throws InvalidArgumentException if a row lacks a column
     */
    public function hydrateAll(array $rows) : array{
        $entities = [];
        foreach($rows as $row){
            $id = $row->get($this->meta->id->column);
            if(!is_int($id) && !is_string($id)){
                throw new LogicException("The row of " . $this->meta->entityClass . " has no usable id");
            }
            $entity = $this->lookup($id);
            if($entity === null){
                $values = [];
                foreach($this->meta->properties as $name => $property){
                    $values[$name] = $row->get($property->column);
                }
                $entity = $this->meta->instantiate();
                $this->manage($entity, $values);
            }
            $entities[] = $entity;
        }
        return $entities;
    }

    /**
     * @return Generator<mixed, mixed, mixed, Entity|null>
     * @throws SqlException
     */
    public function findById(int|string $id) : Generator{
        $entity = $this->lookup($id);
        if($entity !== null){
            return $entity;
        }
        yield from $this->context->flushIfPending();
        $row = yield from $this->query()->where($this->meta->id->column->eq($id))->fetchOne();
        return $row === null ? null : $this->hydrateAll([$row])[0];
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
        $where = $this->buildWhere($criteria);
        if($where !== null){
            $query->where($where);
        }
        $query->orderBy(...$this->buildOrder($orderBy));
        if($limit !== null || $offset > 0){
            $query->limit($limit ?? PHP_INT_MAX, $offset);
        }
        yield from $this->context->flushIfPending();
        return $this->hydrateAll(yield from $query->fetchAll());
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
        $where = $this->buildWhere($criteria);
        if($where !== null){
            $query->where($where);
        }
        yield from $this->context->flushIfPending();
        return yield from $query->count();
    }

    /**
     * Sends the changes and the new entities of this store, in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException the first failure
     */
    public function flush() : Generator{
        $errors = [];
        $writes = [...$this->collectInserts($errors), ...$this->collectUpdates($errors)];
        yield from $this->context->execute($writes, $errors);
    }

    /**
     * Sends the changes of one entity, or inserts it if it is queued, and waits for the result.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity does not belong to this store
     */
    public function save(Entity $entity) : Generator{
        $this->assertKnown($entity);
        $errors = [];
        $writes = [...$this->collectInserts($errors, $entity), ...$this->collectUpdates($errors, $entity)];
        yield from $this->context->execute($writes, $errors);
    }

    /**
     * Deletes the row now and detaches the entity. A queued entity is only dropped from the queue.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity does not belong to this store
     */
    public function remove(Entity $entity) : Generator{
        $this->assertKnown($entity);
        $state = $entity->libdbState();
        if($state === null){
            unset($this->pending[spl_object_id($entity)]);
            return;
        }
        $id = $state->getValue($this->meta->id->name);
        yield from $this->context->acquire();
        try{
            yield from (new DeleteQuery($this->context->getRunner(), $this->meta->table))
                ->where($this->meta->id->column->eq($id))
                ->execute();
        }finally{
            $this->context->release();
        }
        $this->forget($entity, $state);
    }

    /**
     * Reloads the values of the row and drops the unsaved changes. The entity is detached if the row is gone.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity is not stored in this store
     */
    public function refresh(Entity $entity) : Generator{
        $this->assertKnown($entity);
        $state = $entity->libdbState()
            ?? throw new LogicException($entity::class . " is not stored yet, there is nothing to refresh");
        $id = $state->getValue($this->meta->id->name);
        $row = yield from $this->query()->where($this->meta->id->column->eq($id))->fetchOne();
        if($row === null){
            $this->forget($entity, $state);
            return;
        }
        $values = [];
        foreach($this->meta->properties as $name => $property){
            $values[$name] = $row->get($property->column);
        }
        unset($this->dirty[spl_object_id($entity)]);
        $state->reset($values);
    }

    /**
     * Builds the INSERT statements of the queued entities.
     *
     * @param list<Throwable> $errors receives the entities that could not be read
     * @param-out list<Throwable> $errors
     * @param Entity|null     $only   only this entity, if it is queued
     *
     * @return list<PendingWrite>
     */
    public function collectInserts(array &$errors, ?Entity $only = null) : array{
        $queue = $this->take($this->pending, $only);
        $groupKeys = [];
        $groupEntities = [];
        $groupValues = [];
        $groupGenerated = [];
        foreach($queue as $key => $entity){
            try{
                [$values, $generated] = $this->readInsertValues($entity);
            }catch(Throwable $e){
                $errors[] = $e;
                continue;
            }
            $this->inserting[$key] = $entity;
            $groupKey = ($generated ? "g:" : "e:") . implode("\0", array_keys($values));
            $groupKeys[$groupKey] = array_keys($values);
            $groupEntities[$groupKey][] = $entity;
            $groupValues[$groupKey][] = $values;
            $groupGenerated[$groupKey] = $generated;
        }

        $runner = $this->context->getRunner();
        $multiRowGenerated = $runner->getDialect()->getType() === DialectType::SQLITE;
        $writes = [];
        foreach($groupKeys as $groupKey => $names){
            $entities = $groupEntities[$groupKey];
            $values = $groupValues[$groupKey];
            $generated = $groupGenerated[$groupKey];
            if($names === [] || ($generated && !$multiRowGenerated)){
                // MySQL may skip ids inside one multi-row INSERT (auto_increment_increment, lock modes), so entities
                // that need a generated id get a statement each. They still travel in one batch.
                foreach($entities as $index => $entity){
                    $writes[] = $this->singleInsertWrite($entity, $values[$index], $generated);
                }
                continue;
            }
            $batch = new BatchInsertQuery(
                $runner,
                $this->meta->table,
                $values,
                function(InsertRow $row, array $item) : void{
                    foreach($item as $name => $value){
                        $row->set($this->meta->properties[$name]->column, $value);
                    }
                }
            );
            $offset = 0;
            foreach($batch->compile() as $query){
                $rows = intdiv(count($query->params), count($names));
                $chunkEntities = array_slice($entities, $offset, $rows);
                $chunkValues = array_slice($values, $offset, $rows);
                // if one row is rejected, the others get their own statements, so that they can still go in
                $split = count($chunkEntities) < 2 ? null : function() use ($chunkEntities, $chunkValues, $generated){
                    $parts = [];
                    foreach($chunkEntities as $index => $entity){
                        $parts[] = $this->singleInsertWrite($entity, $chunkValues[$index], $generated);
                    }
                    return $parts;
                };
                // BatchInsertQuery compiles CHANGE statements, which do not report the insert id
                $writes[] = $this->insertWrite(
                    new CompiledQuery($query->sql, $query->params, QueryMode::INSERT),
                    $chunkEntities,
                    $chunkValues,
                    $generated,
                    $split
                );
                $offset += $rows;
            }
        }
        return $writes;
    }

    /**
     * Builds the UPDATE statements of the entities with changes, one per entity with only the changed columns.
     *
     * @param list<Throwable> $errors receives the entities that could not be read
     * @param-out list<Throwable> $errors
     * @param Entity|null     $only   only this entity, if it has changes
     *
     * @return list<PendingWrite>
     */
    public function collectUpdates(array &$errors, ?Entity $only = null) : array{
        $writes = [];
        foreach($this->take($this->dirty, $only) as $entity){
            $state = $entity->libdbState();
            if($state === null || $state->isDetached()){
                continue;
            }
            try{
                $changes = $state->takeChanges();
            }catch(Throwable $e){
                $errors[] = $e;
                continue;
            }
            if($changes === []){
                continue;
            }
            $update = new UpdateQuery($this->context->getRunner(), $this->meta->table);
            foreach($changes as $name => $value){
                $update->set($this->meta->properties[$name]->column, $value);
            }
            $update->where($this->meta->id->column->eq($state->getValue($this->meta->id->name)));
            $names = array_keys($changes);
            $writes[] = new PendingWrite(
                $update->compile(),
                static function(QueryResult $result) : void{
                },
                function() use ($entity, $state, $names) : void{
                    $state->restoreChanges($names);
                    if(!$this->closed && !$state->isDetached()){
                        // not scheduled again: a failing entity must not make every tick retry it
                        $this->dirty[spl_object_id($entity)] = $entity;
                    }
                }
            );
        }
        return $writes;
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
     * @param array<string, mixed> $values
     */
    private function singleInsertWrite(Entity $entity, array $values, bool $generated) : PendingWrite{
        $insert = new InsertQuery($this->context->getRunner(), $this->meta->table);
        foreach($values as $name => $value){
            $insert->set($this->meta->properties[$name]->column, $value);
        }
        return $this->insertWrite($insert->compile(), [$entity], [$values], $generated, null);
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
            function() use ($entities) : void{
                foreach($entities as $entity){
                    unset($this->inserting[spl_object_id($entity)]);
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
        if($generated){
            $last = $result->insertId
                ?? throw new LogicException("The database reported no generated id for " . $this->meta->entityClass);
            $first = $last - count($entities) + 1;
            if($result->affectedRows !== count($entities)){
                throw new LogicException(
                    "Inserted " . $result->affectedRows . " rows of " . $this->meta->entityClass
                    . " instead of " . count($entities)
                );
            }
        }
        $error = null;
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
        $state = $entity->libdbState();
        foreach($current as $name => $value){
            if($state !== null && $value !== ($values[$name] ?? null)){
                $state->forceChange($name, $value);
                $this->markDirty($entity);
            }
        }
    }

    /**
     * Takes over the persisted properties of an entity: they are unset, so PHP calls the magic methods of
     * {@link Entity} for them, and their values live in the {@link EntityState}.
     *
     * @param array<string, mixed> $values every persisted property by name, including the id
     */
    private function manage(Entity $entity, array $values) : void{
        foreach($this->meta->properties as $name => $property){
            if(!$property->readonly){
                unset($entity->$name);
            }elseif(!$property->isInitialized($entity)){
                $property->initialize($entity, $values[$name] ?? null);
            }
        }
        $entity->libdbAttach(new EntityState($this, $this->meta, $values));
        $id = $values[$this->meta->id->name] ?? null;
        if(!is_int($id) && !is_string($id)){
            throw new LogicException($this->meta->entityClass . " has no usable id");
        }
        if(count($this->identity) >= $this->pruneAt){
            $this->identity = array_filter(
                $this->identity,
                static fn(WeakReference $reference) : bool => $reference->get() !== null
            );
            $this->pruneAt = max(256, count($this->identity) * 2);
        }
        $this->identity[$id] = WeakReference::create($entity);
    }

    private function lookup(int|string $id) : ?Entity{
        $entity = ($this->identity[$id] ?? null)?->get();
        return $entity !== null && $entity->libdbState()?->isDetached() === false ? $entity : null;
    }

    private function forget(Entity $entity, EntityState $state) : void{
        $id = $state->getValue($this->meta->id->name);
        if(is_int($id) || is_string($id)){
            unset($this->identity[$id]);
        }
        unset($this->dirty[spl_object_id($entity)]);
        $state->detach();
    }

    private function assertOpen() : void{
        if($this->closed){
            throw new LogicException("The transaction of " . $this->meta->entityClass . " has ended");
        }
    }

    private function assertKnown(Entity $entity) : void{
        $this->assertOpen();
        $state = $entity->libdbState();
        $key = spl_object_id($entity);
        if($state === null ? !isset($this->pending[$key]) : $state->getStore() !== $this){
            throw new LogicException($entity::class . " is not stored by this repository");
        }
        if($state?->isDetached() === true){
            throw new LogicException($entity::class . " is detached (removed, or its transaction has ended)");
        }
    }

    /**
     * @param array<string, mixed> $criteria property name => value. null means IS NULL, a list means IN
     *
     * @return Expression<bool>|null
     * @throws InvalidArgumentException
     */
    private function buildWhere(array $criteria) : ?Expression{
        $conditions = [];
        foreach($criteria as $name => $value){
            $property = $this->meta->properties[$name] ?? throw new InvalidArgumentException(
                $this->meta->entityClass . " has no persisted property " . $name
            );
            if($property->isJson()){
                throw new InvalidArgumentException("Cannot filter by the array property " . $name);
            }
            if(is_array($value)){
                $conditions[] = $property->column->inList(array_values(array_map(
                    fn(mixed $item) : mixed => $property->coerce($item, $this->meta->entityClass),
                    $value
                )));
            }elseif($value === null){
                $conditions[] = $property->column->isNull();
            }else{
                $conditions[] = $property->column->eq($property->coerce($value, $this->meta->entityClass));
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
