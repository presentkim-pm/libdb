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
use kim\present\libdb\query\ResultRow;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\SqlException;
use LogicException;

/**
 * Loads, creates and saves the entities of one class. Get it from `$db->entities(User::class)` or
 * `$tx->entities(User::class)`.
 *
 * Loading the same row twice returns the same object. Changes made to an entity are collected and sent as one UPDATE
 * per entity by the next flush: at the end of the server tick when the database was opened with
 * {@link \kim\present\libdb\Database::create()}, or when you call {@link flush()}, `$entity->save()`,
 * `$db->flush()`, `$db->waitAll()` or `$db->close()`.
 *
 * @template E of Entity
 */
final class EntityRepository{
    /**
     * @internal use `$db->entities()`
     *
     * @param class-string<E> $entityClass
     */
    public function __construct(
        private readonly EntityStore $store,
        private readonly string $entityClass
    ){
        if($store->getEntityClass() !== $entityClass){
            throw new LogicException("The store belongs to " . $store->getEntityClass() . ", not " . $entityClass);
        }
    }

    /**
     * Finds the entity with the primary key.
     *
     * @return Generator<mixed, mixed, mixed, E|null>
     * @throws SqlException
     */
    public function findById(int|string $id) : Generator{
        $entity = yield from $this->store->findById($id);
        return $entity === null ? null : $this->narrow($entity);
    }

    /**
     * Finds the entities that match the condition, or all of them without one.
     *
     * @param Expression<bool>|null $where
     *
     * @return Generator<mixed, mixed, mixed, list<E>>
     * @throws SqlException
     */
    public function find(?Expression $where = null, ?int $limit = null) : Generator{
        return $this->narrowAll(yield from $this->store->find($where, $limit));
    }

    /**
     * Finds one entity that matches the condition.
     *
     * @param Expression<bool> $where
     *
     * @return Generator<mixed, mixed, mixed, E|null>
     * @throws SqlException
     */
    public function findOne(Expression $where) : Generator{
        $entity = yield from $this->store->findOne($where);
        return $entity === null ? null : $this->narrow($entity);
    }

    /**
     * Finds every entity of the table.
     *
     * @return Generator<mixed, mixed, mixed, list<E>>
     * @throws SqlException
     */
    public function all() : Generator{
        return $this->narrowAll(yield from $this->store->find(null, null));
    }

    /**
     * Inserts a row. The closure sets the columns of the new entity, which has no id yet. The returned entity has the
     * generated id and the defaults of the database. Primary keys that are not generated must be set in the closure.
     *
     * @param Closure(E) : void $init
     *
     * @return Generator<mixed, mixed, mixed, E>
     * @throws SqlException if the INSERT fails, for example on a unique or NOT NULL violation
     */
    public function create(Closure $init) : Generator{
        $entity = $this->narrow($this->store->newEntity());
        $init($entity);
        return $this->narrow(yield from $this->store->insert($entity));
    }

    /**
     * Sends the unsaved changes of every entity of this repository now.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException the first failure, after all entities were tried. Entities that failed stay dirty.
     */
    public function flush() : Generator{
        yield from $this->store->flush();
    }

    /**
     * Starts a SELECT of the entity columns, to add joins, ordering and limits. Pass the rows to {@link wrapRows()}.
     */
    public function query() : SelectQuery{
        return $this->store->query();
    }

    /**
     * Turns the rows of {@link query()} into entities, reusing the entities that are already loaded.
     *
     * @param list<ResultRow> $rows
     *
     * @return list<E>
     * @throws \InvalidArgumentException if a row lacks a column of the entity
     */
    public function wrapRows(array $rows) : array{
        return $this->narrowAll($this->store->wrap($rows));
    }

    /**
     * @param list<Entity> $entities
     *
     * @return list<E>
     */
    private function narrowAll(array $entities) : array{
        $narrowed = [];
        foreach($entities as $entity){
            $narrowed[] = $this->narrow($entity);
        }
        return $narrowed;
    }

    /** @return E */
    private function narrow(Entity $entity) : Entity{
        return $entity instanceof $this->entityClass ? $entity : throw new LogicException("Unexpected entity " . $entity::class);
    }
}
