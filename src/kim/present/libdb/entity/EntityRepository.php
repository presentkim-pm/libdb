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
use InvalidArgumentException;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\query\ResultRow;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\QueryMode;
use kim\present\libdb\schema\Column;
use kim\present\libdb\SqlException;
use LogicException;

/**
 * Loads, creates and saves the entities of one class. Get it from `$db->entities(User::class)` or
 * `$tx->entities(User::class)`.
 *
 * Loading the same row twice returns the same object, and `findById()` answers from memory when the entity is
 * already loaded. Changes made to a loaded entity and entities queued with {@link persist()} are sent together, in one
 * batch, at the end of the server tick when the database was opened with
 * {@link \kim\present\libdb\Database::create()}, or when you call {@link flush()}, {@link save()}, {@link add()},
 * `$db->flush()`, `$db->waitAll()` or `$db->close()`. Finders send what is waiting first, so they see your changes.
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
        if($store->getMetadata()->entityClass !== $entityClass){
            throw new LogicException(
                "The store belongs to " . $store->getMetadata()->entityClass . ", not " . $entityClass
            );
        }
    }

    /**
     * Creates the table and its indexes if they do not exist yet.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     */
    public function createTable() : Generator{
        $runner = $this->store->getRunner();
        foreach($runner->getDialect()->compileCreateTable($this->store->getMetadata()->table) as $sql){
            yield from $runner->run(new CompiledQuery($sql, [], QueryMode::GENERIC));
        }
    }

    /**
     * Finds the entity with the id. An entity that is already loaded is returned without a query.
     *
     * @return Generator<mixed, mixed, mixed, E|null>
     * @throws SqlException
     */
    public function findById(int|string $id) : Generator{
        $entity = yield from $this->store->findById($id);
        return $entity === null ? null : $this->narrow($entity);
    }

    /**
     * Finds the entities whose properties equal the values: `null` matches NULL, a list matches any of its values.
     * Several criteria must all match.
     *
     * @param array<string, mixed>  $criteria property name => value
     * @param array<string, string> $orderBy  property name => "ASC" or "DESC"
     *
     * @return Generator<mixed, mixed, mixed, list<E>>
     * @throws SqlException
     * @throws InvalidArgumentException if a property is unknown, an array property, or a value does not fit
     */
    public function findBy(array $criteria = [], array $orderBy = [], ?int $limit = null, int $offset = 0) : Generator{
        return $this->narrowAll(yield from $this->store->find($criteria, $orderBy, $limit, $offset));
    }

    /**
     * Finds the first entity that matches the criteria, see {@link findBy()}.
     *
     * @param array<string, mixed>  $criteria
     * @param array<string, string> $orderBy
     *
     * @return Generator<mixed, mixed, mixed, E|null>
     * @throws SqlException
     * @throws InvalidArgumentException
     */
    public function findOneBy(array $criteria, array $orderBy = []) : Generator{
        $found = yield from $this->store->find($criteria, $orderBy, 1, 0);
        return isset($found[0]) ? $this->narrow($found[0]) : null;
    }

    /**
     * Finds every entity of the table.
     *
     * @return Generator<mixed, mixed, mixed, list<E>>
     * @throws SqlException
     */
    public function findAll() : Generator{
        return $this->narrowAll(yield from $this->store->find([], [], null, 0));
    }

    /**
     * Counts the rows that match the criteria, see {@link findBy()}.
     *
     * @param array<string, mixed> $criteria
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException
     * @throws InvalidArgumentException
     */
    public function count(array $criteria = []) : Generator{
        return yield from $this->store->count($criteria);
    }

    /**
     * Queues a new entity. Nothing is sent now: the INSERT goes out with the next flush, in a multi-row INSERT
     * together with the other new entities of the same shape. The entity is a plain object until then, and an
     * auto increment id is filled in by the flush.
     *
     * @param E $entity
     *
     * @throws LogicException if the entity is already stored, or a property without a default is not set
     */
    public function persist(Entity $entity) : void{
        $this->store->persist($entity);
    }

    /**
     * Inserts a new entity now and waits. Its auto increment id is filled in afterwards.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException if the INSERT fails, for example on a unique violation. The entity stays a plain object
     * @throws LogicException see {@link persist()}
     */
    public function add(Entity $entity) : Generator{
        $this->store->persist($entity);
        yield from $this->store->save($entity);
    }

    /**
     * Deletes the row now and waits. The entity is detached afterwards: it can still be read, but changing it
     * throws. An entity that was only queued is dropped from the queue.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity is not stored by this repository
     */
    public function remove(Entity $entity) : Generator{
        yield from $this->store->remove($entity);
    }

    /**
     * Sends the pending changes of this entity now and waits. A queued entity is inserted.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException the entity stays changed, so a later flush tries again
     * @throws LogicException if the entity is not stored by this repository
     */
    public function save(Entity $entity) : Generator{
        yield from $this->store->save($entity);
    }

    /**
     * Reloads the values from the database and drops the changes that were not sent. If the row is gone, the entity
     * is detached.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity is not stored by this repository
     */
    public function refresh(Entity $entity) : Generator{
        yield from $this->store->refresh($entity);
    }

    /**
     * Sends everything that is waiting in this repository, new entities and changes, in one batch. The batch of the
     * tick flush also holds the other repositories.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException the first failure. The statements that did not fail were sent
     */
    public function flush() : Generator{
        yield from $this->store->flush();
    }

    /**
     * Returns the column of a property, to build conditions of the query DSL.
     *
     * @return Column<mixed>
     * @throws InvalidArgumentException if the property is not persisted
     */
    public function column(string $property) : Column{
        return ($this->store->getMetadata()->properties[$property] ?? throw new InvalidArgumentException(
            $this->entityClass . " has no persisted property " . $property
        ))->column;
    }

    /**
     * Starts a SELECT of all columns, to add joins, conditions and ordering. Pass the rows to {@link wrapRows()}.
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
     * @throws InvalidArgumentException if a row lacks a column of the entity
     */
    public function wrapRows(array $rows) : array{
        return $this->narrowAll($this->store->hydrateAll($rows));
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
        return $entity instanceof $this->entityClass
            ? $entity
            : throw new LogicException("Unexpected entity " . $entity::class);
    }
}
