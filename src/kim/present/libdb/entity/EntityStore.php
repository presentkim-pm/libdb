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
use kim\present\libdb\expr\Expression;
use kim\present\libdb\query\DeleteQuery;
use kim\present\libdb\query\InsertQuery;
use kim\present\libdb\query\ResultRow;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\query\UpdateQuery;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SqlException;
use LogicException;
use ReflectionClass;
use ReflectionObject;
use ReflectionProperty;
use Throwable;
use WeakReference;

/**
 * The state shared by every {@link EntityRepository} of one entity class on one query runner: the table mapping,
 * the identity map and the entities with unsaved changes. It is not generic, so the database can keep one per class.
 *
 * @internal use {@link EntityRepository}
 */
final class EntityStore{
    private readonly Table $table;
    /** @var array<string, Column<mixed>> property name => column */
    private array $columns = [];
    /** @var Column<mixed> */
    private readonly Column $primaryColumn;
    private readonly string $primaryProperty;
    /** @var array<int|string, WeakReference<Entity>> */
    private array $identity = [];
    private int $pruneAt = 256;
    /** @var array<int, Entity> entities with unsaved changes by spl_object_id, kept alive until flushed */
    private array $dirty = [];
    private bool $closed = false;

    /**
     * @param class-string<Entity>  $entityClass
     * @param (Closure() : void)|null $onDirty called whenever an entity becomes dirty
     *
     * @throws LogicException if the table cannot be used for entities
     */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly string $entityClass,
        private readonly ?Closure $onDirty
    ){
        $tableClass = $entityClass::getTableClass();
        $reflection = new ReflectionClass($tableClass);
        if($reflection->isAbstract() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0){
            throw new LogicException("Table " . $tableClass . " needs a constructor without required parameters to be used by " . $entityClass);
        }
        $this->table = $reflection->newInstance();

        foreach((new ReflectionObject($this->table))->getProperties(ReflectionProperty::IS_PUBLIC) as $property){
            if($property->isStatic() || !$property->isInitialized($this->table)){
                continue;
            }
            $value = $property->getValue($this->table);
            if($value instanceof Column){
                $this->columns[$property->getName()] = $value;
            }
        }

        $key = $this->table->getPrimaryKey();
        if(count($key) !== 1){
            throw new LogicException("Table " . $tableClass . " needs a single-column primary key to be used by " . $entityClass);
        }
        $primary = $key[0];
        foreach($this->columns as $name => $column){
            if($column->getName() === $primary->getName()){
                $this->primaryColumn = $column;
                $this->primaryProperty = $name;
                return;
            }
        }
        throw new LogicException("The primary key of " . $tableClass . " is not a public property, so " . $entityClass . " cannot map it");
    }

    /** @return class-string<Entity> */
    public function getEntityClass() : string{
        return $this->entityClass;
    }

    /**
     * @return Column<mixed>
     * @throws LogicException if the table has no such property
     */
    public function getColumn(string $property) : Column{
        return $this->columns[$property] ?? throw new LogicException($this->entityClass . " has no property " . $property);
    }

    public function getPrimaryProperty() : string{
        return $this->primaryProperty;
    }

    public function isPrimaryProperty(string $property) : bool{
        return $property === $this->primaryProperty;
    }

    public function isClosed() : bool{
        return $this->closed;
    }

    public function hasDirty() : bool{
        return $this->dirty !== [];
    }

    /** Detaches every entity: they cannot be changed, saved or deleted afterwards. */
    public function close() : void{
        $this->closed = true;
        $this->dirty = [];
    }

    public function markDirty(Entity $entity) : void{
        $this->dirty[spl_object_id($entity)] = $entity;
        if($this->onDirty !== null){
            ($this->onDirty)();
        }
    }

    /** A SELECT of the mapped columns, for {@link EntityRepository::query()}. */
    public function query() : SelectQuery{
        return new SelectQuery($this->runner, $this->table, array_values($this->columns));
    }

    /** Creates an entity in the creating state, where properties can be set without becoming dirty. */
    public function newEntity() : Entity{
        $entity = (new ReflectionClass($this->entityClass))->newInstanceWithoutConstructor();
        $entity->attach($this, [], true);
        return $entity;
    }

    /**
     * Turns rows into entities. A row of a known entity updates the values of that entity, except for its unsaved
     * changes, and returns the same object.
     *
     * @param list<ResultRow> $rows rows that selected every column of the table, see {@link query()}
     *
     * @return list<Entity>
     * @throws \InvalidArgumentException if a row lacks a column
     */
    public function wrap(array $rows) : array{
        $this->prune();
        $entities = [];
        foreach($rows as $row){
            $values = $this->readRow($row);
            $id = $this->keyOf($values);
            $entity = ($this->identity[$id] ?? null)?->get();
            if($entity === null || $entity->isDeleted()){
                $entity = (new ReflectionClass($this->entityClass))->newInstanceWithoutConstructor();
                $entity->attach($this, $values, false);
                $this->identity[$id] = WeakReference::create($entity);
            }else{
                $entity->mergeLoaded($values);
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
        $row = yield from $this->query()->where($this->primaryColumn->eq($id))->fetchOne();
        return $row === null ? null : $this->wrap([$row])[0];
    }

    /**
     * @param Expression<bool>|null $where
     *
     * @return Generator<mixed, mixed, mixed, list<Entity>>
     * @throws SqlException
     */
    public function find(?Expression $where, ?int $limit) : Generator{
        $query = $this->query();
        if($where !== null){
            $query->where($where);
        }
        if($limit !== null){
            $query->limit($limit);
        }
        return $this->wrap(yield from $query->fetchAll());
    }

    /**
     * @param Expression<bool> $where
     *
     * @return Generator<mixed, mixed, mixed, Entity|null>
     * @throws SqlException
     */
    public function findOne(Expression $where) : Generator{
        $row = yield from $this->query()->where($where)->fetchOne();
        return $row === null ? null : $this->wrap([$row])[0];
    }

    /**
     * Inserts the values set on a new entity, then loads the row to get the defaults and the generated id.
     *
     * @return Generator<mixed, mixed, mixed, Entity>
     * @throws SqlException
     * @throws LogicException if the entity is not new, or the row has no id
     */
    public function insert(Entity $entity) : Generator{
        $this->assertOpen();
        $set = $entity->getCreatingValues();
        $insert = new InsertQuery($this->runner, $this->table);
        foreach($set as $name => $value){
            $insert->set($this->getColumn($name), $value);
        }
        $insertId = yield from $insert->execute();
        $id = $set[$this->primaryProperty] ?? ($insertId > 0 ? $insertId : null);
        if(!is_int($id) && !is_string($id)){
            throw new LogicException("The database generated no id for the new " . $this->entityClass);
        }
        $row = yield from $this->query()->where($this->primaryColumn->eq($id))->fetchOne();
        if($row === null){
            throw new LogicException("The inserted row of " . $this->entityClass . " with id " . $id . " cannot be read back");
        }
        $values = $this->readRow($row);
        $entity->finishCreate($values);
        $this->identity[$this->keyOf($values)] = WeakReference::create($entity);
        return $entity;
    }

    /**
     * Sends the unsaved changes of the entity as one UPDATE of the changed columns.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException the entity stays dirty then
     */
    public function flushEntity(Entity $entity) : Generator{
        $changes = $entity->takeChanges();
        unset($this->dirty[spl_object_id($entity)]);
        if($changes === [] || $entity->isDeleted()){
            return;
        }
        $update = new UpdateQuery($this->runner, $this->table);
        foreach($changes as $name => $value){
            $update->set($this->getColumn($name), $value);
        }
        $update->where($this->primaryColumn->eq($entity->getId()));
        try{
            yield from $update->execute();
        }catch(Throwable $e){
            $entity->restoreChanges(array_keys($changes));
            $this->dirty[spl_object_id($entity)] = $entity;
            throw $e;
        }
    }

    /**
     * Flushes every dirty entity, then rethrows the first failure. The entities that failed stay dirty.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     */
    public function flush() : Generator{
        $error = null;
        foreach($this->dirty as $entity){
            try{
                yield from $this->flushEntity($entity);
            }catch(SqlException $e){
                $error ??= $e;
            }
        }
        if($error !== null){
            throw $error;
        }
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     */
    public function deleteEntity(Entity $entity) : Generator{
        yield from (new DeleteQuery($this->runner, $this->table))->where($this->primaryColumn->eq($entity->getId()))->execute();
        unset($this->dirty[spl_object_id($entity)], $this->identity[$entity->getId()]);
        $entity->markDeleted();
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     */
    public function refreshEntity(Entity $entity) : Generator{
        $row = yield from $this->query()->where($this->primaryColumn->eq($entity->getId()))->fetchOne();
        unset($this->dirty[spl_object_id($entity)]);
        if($row === null){
            unset($this->identity[$entity->getId()]);
            $entity->markDeleted();
            return;
        }
        $entity->resetTo($this->readRow($row));
    }

    private function assertOpen() : void{
        if($this->closed){
            throw new LogicException("The transaction of " . $this->entityClass . " has ended");
        }
    }

    /**
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    private function readRow(ResultRow $row) : array{
        $values = [];
        foreach($this->columns as $name => $column){
            $values[$name] = $row->get($column);
        }
        return $values;
    }

    /** @param array<string, mixed> $values */
    private function keyOf(array $values) : int|string{
        $id = $values[$this->primaryProperty] ?? null;
        return is_int($id) || is_string($id) ? $id : throw new LogicException("The row has no usable primary key value");
    }

    /** Drops the identity entries of collected entities once the map has grown. */
    private function prune() : void{
        if(count($this->identity) < $this->pruneAt){
            return;
        }
        $this->identity = array_filter($this->identity, static fn(WeakReference $ref) : bool => $ref->get() !== null);
        $this->pruneAt = max(256, count($this->identity) * 2);
    }
}
