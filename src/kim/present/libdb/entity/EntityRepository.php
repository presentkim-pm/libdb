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
 * `$db->flush()`, `$db->waitAll()` or `$db->close()`. Finders wait for the writes that are on their way and send what is
 * waiting first, so they see your changes.
 *
 * Inside a transaction, `$tx->entities(User::class)` returns repositories that share the loaded objects of
 * `$db->entities(User::class)`: the same row is the same object.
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
     * @throws InvalidArgumentException if the id is not of the type of the `#[Id]` property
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
     * @throws EntityFlushException if the INSERT fails, for example on a unique violation, naming the entity. The
     *                              entity stays a plain object and is not retried; after a temporary error (a lock
     *                              timeout, a lost connection) it stays queued and is retried, and the message says so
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
     * @throws EntityFlushException the entity stays changed (or queued, after a temporary error that is retried by
     *                              itself), so a later flush tries again
     * @throws LogicException if the entity is not stored by this repository, or an entity of a running transaction is
     *                        saved from the body of a transaction (outside of one, save() waits for the transaction)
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
     * @throws EntityFlushException if an entity could not be written. It names them: entities whose INSERT was rejected
     *                              are dropped, entities that failed because of a temporary error are queued again
     */
    public function flush() : Generator{
        yield from $this->store->flush();
    }

    /**
     * Returns whether the entity is stored by the database of this repository: it was loaded or inserted, and not
     * removed, evicted or detached by a closed database.
     *
     * @param E $entity
     */
    public function isStored(Entity $entity) : bool{
        return $this->store->isStored($entity);
    }

    /**
     * Finds the first entity that matches the criteria, or creates a new one that is queued for INSERT with the
     * criteria values set. The usual way to load the data of a player on join.
     *
     * The new entity is created without running its constructor; properties keep their declared defaults. Set the
     * other properties in `$init`, which runs before the entity is queued.
     *
     * @param array<string, mixed>     $criteria property name => value; every value must be a single value
     * @param (Closure(E) : mixed)|null $init     sets the properties of a new entity
     *
     * @return Generator<mixed, mixed, mixed, E>
     * @throws SqlException
     * @throws InvalidArgumentException if a property is unknown, or a value does not fit or is a list
     * @throws LogicException if a property of the new entity without a default is still not set
     */
    public function findOrNew(array $criteria, ?Closure $init = null) : Generator{
        $found = yield from $this->findOneBy($criteria);
        if($found !== null){
            return $found;
        }
        $entity = $this->narrow($this->store->newEntity($criteria));
        if($init !== null){
            $init($entity);
        }
        $this->store->persist($entity);
        return $entity;
    }

    /**
     * Deletes every row that matches the criteria and waits. The entities that are loaded and match are detached,
     * like after {@link remove()}. What is waiting for a flush is written first, so that it is deleted as well.
     *
     * @param array<string, mixed> $criteria property name => value, see {@link findBy()}; at least one
     *
     * @return Generator<mixed, mixed, mixed, int> the number of deleted rows
     * @throws SqlException
     * @throws InvalidArgumentException if there is no criterion, a property is unknown or a value does not fit
     */
    public function deleteBy(array $criteria) : Generator{
        return yield from $this->store->deleteBy($criteria);
    }

    /**
     * Drops the entity from the loaded entities and detaches it: it can still be read, but not changed. The next load
     * of its row creates a new object. Use it for data that is not needed any more, such as a player that left.
     *
     * @param E $entity
     *
     * @throws LogicException if the entity has unsaved changes (call {@link save()} first) or is not stored
     */
    public function evict(Entity $entity) : void{
        $this->store->evict($entity);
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
     * Like the finders, it waits for the entity writes that are on their way and sends the ones that are waiting
     * before it runs.
     */
    public function query() : SelectQuery{
        return $this->store->syncedQuery();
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
        return $this->narrowAll($this->store->hydrateRows($rows));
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
