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
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\SchemaInspector;
use kim\present\libdb\SchemaMismatchException;
use kim\present\libdb\SqlException;
use LogicException;

/**
 * Loads, creates and saves the entities of one class. Get it from `$db->entities(User::class)` or
 * `$tx->entities(User::class)`.
 *
 * Loading the same row twice returns the same object, and `findById()` answers from memory when the entity is
 * already loaded. Every write method (`persist()`, `add()`, `save()`, `remove()`, `deleteBy()`) registers its effect
 * when it is called, and returns a generator that only waits for the result: if you forget to `yield from` it, the
 * write still happens, with the flush at the end of the server tick when the database was opened with
 * {@link \kim\present\libdb\Database::create()}, or when you call {@link flush()}, `$db->flush()`, `$db->waitAll()` or
 * `$db->close()`. Finders wait for the writes that are on their way and send what is waiting first, so they see your
 * changes.
 *
 * Inside a transaction, `$tx->entities(User::class)` returns repositories that share the loaded objects of
 * `$db->entities(User::class)`: the same row is the same object. Its finders always read the row (and lock it on
 * MySQL), and update the properties of the loaded object that have no unsent change.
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
     * Creates the table and its indexes if they do not exist yet. If the table exists, its columns must be the ones of
     * the entity: a table that lacks a property (an entity that gained one) is reported, and
     * {@link addMissingColumns()} fixes it.
     *
     * While it runs, the finders and writes of this entity class (from any repository object of the database, and the
     * flush at the end of the tick) wait for it, and fail with its exception if it fails: you do not need to wait for
     * it before you use the entities. Wait for it (`yield from`) to find out whether it succeeded. Transactions do not
     * wait: create the tables before you open them. Raw queries and the query DSL do not wait either.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException if the CREATE or the check of the columns fails
     * @throws SchemaMismatchException if the table exists with other columns than the entity (only the column names are
     *                                 compared, not types, nullability or indexes)
     * @throws DatabaseClosedException if the database is closed
     */
    public function createTable() : Generator{
        yield from $this->store->schemaChange(
            SchemaInspector::create($this->store->getRunner(), $this->store->getMetadata()->table)
        );
    }

    /**
     * Adds the columns of the entity that the existing table lacks: an entity that gained a property. Only nullable
     * columns, and columns with a default value (a property with a default) can be added to a table that holds rows.
     * Like {@link createTable()} it makes the finders and writes of this entity class wait until it is done.
     *
     * @return Generator<mixed, mixed, mixed, list<string>> the names of the added columns
     * @throws SqlException if an ALTER TABLE fails
     * @throws SchemaMismatchException if a column cannot be added, or the table does not exist
     * @throws DatabaseClosedException if the database is closed
     */
    public function addMissingColumns() : Generator{
        return yield from $this->store->schemaChange(
            SchemaInspector::addMissingColumns($this->store->getRunner(), $this->store->getMetadata()->table)
        );
    }

    /**
     * Compares the type and the nullability of the columns of the table with the entity, without throwing and without
     * changing anything. {@link createTable()} compares names only, so a property whose type or nullability changed
     * passes it; this finds that kind of drift. See {@link SchemaInspector::differences()} for what is compared.
     *
     * @return Generator<mixed, mixed, mixed, list<array{column: string, aspect: 'type'|'nullable', expected: string, actual: string}>> empty if the table matches or does not exist
     * @throws SqlException if the query fails
     * @throws DatabaseClosedException if the database is closed
     */
    public function schemaDifferences() : Generator{
        return yield from SchemaInspector::differences($this->store->getRunner(), $this->store->getMetadata()->table);
    }

    /**
     * Finds the entity with the id. An entity that is already loaded is returned without a query, unless it was
     * invalidated or you ask for a fresh read. Inside a transaction the row is always read.
     *
     * @param bool $fresh read the row even if the entity is loaded, and update the properties of the loaded object that
     *                    have no unsent change (for data that other servers change)
     *
     * @return Generator<mixed, mixed, mixed, E|null> null if there is no such row
     * @throws SqlException if the query fails
     * @throws InvalidArgumentException if the id is not of the type of the `#[Id]` property
     * @throws DatabaseClosedException if the database is closed
     */
    public function findById(int|string $id, bool $fresh = false) : Generator{
        $entity = yield from $this->store->findById($id, $fresh);
        return $entity === null ? null : $this->narrow($entity);
    }

    /**
     * Finds the entities whose properties equal the values: `null` matches NULL, a list matches any of its values.
     * Several criteria must all match.
     *
     * @param array<string, mixed>           $criteria property name => value
     * @param array<string, 'ASC'|'DESC'>    $orderBy  property name => direction
     *
     * @return Generator<mixed, mixed, mixed, list<E>>
     * @throws SqlException if the query fails
     * @throws InvalidArgumentException if a property is unknown, an array property (arrays cannot be searched), or a
     *                                  value does not fit
     * @throws DatabaseClosedException if the database is closed
     */
    public function findBy(array $criteria = [], array $orderBy = [], ?int $limit = null, int $offset = 0) : Generator{
        return $this->narrowAll(yield from $this->store->find($criteria, $orderBy, $limit, $offset));
    }

    /**
     * Finds the first entity that matches the criteria, see {@link findBy()}.
     *
     * @param array<string, mixed>        $criteria
     * @param array<string, 'ASC'|'DESC'> $orderBy
     *
     * @return Generator<mixed, mixed, mixed, E|null> null if nothing matches
     * @throws SqlException if the query fails
     * @throws InvalidArgumentException as {@link findBy()}
     * @throws DatabaseClosedException if the database is closed
     */
    public function findOneBy(array $criteria, array $orderBy = []) : Generator{
        $found = yield from $this->store->find($criteria, $orderBy, 1, 0);
        return isset($found[0]) ? $this->narrow($found[0]) : null;
    }

    /**
     * Finds every entity of the table. The whole table is loaded into memory: for a big table use {@link findBy()}
     * with a limit, or {@link where()}.
     *
     * @return Generator<mixed, mixed, mixed, list<E>>
     * @throws SqlException if the query fails
     * @throws DatabaseClosedException if the database is closed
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
     * @throws SqlException if the query fails
     * @throws InvalidArgumentException as {@link findBy()}
     * @throws DatabaseClosedException if the database is closed
     */
    public function count(array $criteria = []) : Generator{
        return yield from $this->store->count($criteria);
    }

    /**
     * Queues a new entity. It is queued when this is called, and the INSERT goes out with the next flush (the end of
     * the server tick, or {@link flush()}), in a multi-row INSERT together with the other new entities of the same
     * shape. The entity is a plain object until then, and an auto increment id is filled in by the flush. A failure of
     * the INSERT is reported by the flush ({@link EntityFlushException}) and by {@link \kim\present\libdb\Database::onError()};
     * use {@link add()} to wait for the result.
     *
     * @param E $entity
     *
     * @throws LogicException if the entity is already stored or queued, a property without a default is not set, or
     *                        the transaction of this repository has finished
     * @throws DatabaseClosedException if the database is closed
     */
    public function persist(Entity $entity) : void{
        $this->store->persist($entity);
    }

    /**
     * Queues a new entity and waits until it is inserted. The entity is queued when this is called, so the INSERT
     * happens even if the result is not awaited. Its auto increment id is filled in afterwards.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void> throws an {@link EntityFlushException} if the INSERT fails, for
     *                                               example on a unique violation (see
     *                                               {@link EntityFlushException::isUniqueViolation()}), naming the
     *                                               entity. The entity stays a plain object and is not retried; after
     *                                               a temporary error (a lock timeout, a lost connection) it stays
     *                                               queued and is retried, and the message says so
     * @throws LogicException see {@link persist()}; thrown when this is called, not when the result is awaited
     * @throws DatabaseClosedException if the database is closed (thrown when this is called)
     * @throws EntityFlushException when the generator is awaited and the INSERT fails, see above
     */
    public function add(Entity $entity) : Generator{
        return $this->store->add($entity);
    }

    /**
     * Removes the entity: it is detached when this is called (it can still be read, changing it throws), and its row is
     * deleted by the next flush; the generator waits for that. A queued entity is only dropped from the queue.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws LogicException if the entity is not stored by this repository, or is detached (thrown when this is
     *                        called)
     * @throws DatabaseClosedException if the database is closed (thrown when this is called)
     * @throws EntityFlushException when the generator is awaited and the DELETE fails for good: the entity is attached
     *                              again
     */
    public function remove(Entity $entity) : Generator{
        return $this->store->remove($entity);
    }

    /**
     * Sends the pending changes of this entity and waits for the result. A new entity (or a queued one) is inserted.
     * The changes are registered already (assigning a property queues them), so the write happens even if the result is
     * not awaited.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws LogicException if the entity is not stored by this repository, or an entity of a running transaction is
     *                        saved from the body of a transaction (outside of one, save() waits for the transaction)
     * @throws DatabaseClosedException if the database is closed (thrown when this is called)
     * @throws EntityFlushException when the generator is awaited and the write fails: the entity stays changed (or
     *                              queued, after a temporary error that is retried by itself); an UPDATE that the
     *                              database rejected is reverted, the entity shows the last saved values again and a
     *                              later flush does not send it again
     * @throws StaleEntityException with a `#[Version]` property, when the row was changed by someone else
     */
    public function save(Entity $entity) : Generator{
        return $this->store->save($entity);
    }

    /**
     * Reloads the values from the database and drops the changes that were not sent. If the row is gone, the entity is
     * detached.
     *
     * @param E $entity
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException if the query fails
     * @throws LogicException if the entity is not stored by this repository
     * @throws DatabaseClosedException if the database is closed
     */
    public function refresh(Entity $entity) : Generator{
        yield from $this->store->refresh($entity);
    }

    /**
     * Drops the changes of the entity that were not sent, without a query: it shows what the database holds again. Use
     * it after a failed save to give up the change.
     *
     * @param E $entity
     *
     * @throws LogicException if the entity is not stored by this repository
     * @throws DatabaseClosedException if the database is closed
     */
    public function discardChanges(Entity $entity) : void{
        $this->store->discardChanges($entity);
    }

    /**
     * Makes the next finder that meets the entity read its row again and update the properties that have no unsent
     * change. Call it when another server changed the row.
     *
     * @param E $entity
     *
     * @throws LogicException if the entity is not stored by this repository
     * @throws DatabaseClosedException if the database is closed
     */
    public function invalidate(Entity $entity) : void{
        $this->store->invalidate($entity);
    }

    /**
     * Like {@link invalidate()} for every loaded entity of this class.
     *
     * @throws DatabaseClosedException if the database is closed
     */
    public function invalidateAll() : void{
        $this->store->invalidateAll();
    }

    /**
     * Sends everything that is waiting in this repository, new entities, changes and removals, in one batch. The batch
     * of the tick flush also holds the other repositories.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws EntityFlushException if an entity could not be written. It names them: entities whose INSERT was rejected
     *                              are dropped, entities that failed because of a temporary error are queued again,
     *                              entities whose UPDATE was rejected are reverted
     * @throws DatabaseClosedException if the database is closed
     */
    public function flush() : Generator{
        yield from $this->store->flush();
    }

    /**
     * Returns whether a repository manages the entity: it is queued for INSERT, being inserted, or stored, and not
     * removed, evicted or detached by a closed database. True right after {@link persist()}.
     *
     * @param E $entity
     */
    public function isManaged(Entity $entity) : bool{
        return $this->store->isManaged($entity);
    }

    /**
     * Returns whether the row of the entity exists in the database: it was loaded or inserted, and not removed, evicted
     * or detached by a closed database. False while it is only queued.
     *
     * @param E $entity
     */
    public function isPersisted(Entity $entity) : bool{
        return $this->store->isPersisted($entity);
    }

    /**
     * Finds the first entity that matches the criteria, or creates a new one that is queued for INSERT with the
     * criteria values set. The usual way to load the data of a player on join. It is not atomic across servers: two
     * servers can both find nothing and both insert. Put a unique index on the criteria and handle the
     * {@link EntityFlushException} (see {@link EntityFlushException::isUniqueViolation()}), then read the row again.
     *
     * The new entity is created without running its constructor; properties keep their declared defaults. Set the
     * other properties in `$init`, which runs before the entity is queued.
     *
     * @param array<string, mixed>      $criteria property name => value; every value must be a single value
     * @param (Closure(E) : mixed)|null $init     sets the properties of a new entity
     *
     * @return Generator<mixed, mixed, mixed, E>
     * @throws SqlException if the lookup fails
     * @throws InvalidArgumentException if a property is unknown, or a value does not fit or is a list
     * @throws LogicException if a property of the new entity without a default is still not set
     * @throws DatabaseClosedException if the database is closed
     */
    public function findOrCreate(array $criteria, ?Closure $init = null) : Generator{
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
     * Deletes every row that matches the criteria and waits. The loaded entities that match are detached when this is
     * called, like after {@link remove()}; what was waiting for a flush when this is called is written first, so that
     * it is deleted as well. The DELETE starts when this is called even if the result is not awaited.
     *
     * @param array<string, mixed> $criteria property name => value, see {@link findBy()}; at least one
     *
     * @return Generator<mixed, mixed, mixed, int> the number of deleted rows
     * @throws InvalidArgumentException if there is no criterion, a property is unknown or a value does not fit
     * @throws DatabaseClosedException if the database is closed (thrown when this is called)
     * @throws SqlException when the generator is awaited and the database rejects the DELETE; the entities are
     *                      attached again
     */
    public function deleteBy(array $criteria) : Generator{
        return $this->store->deleteBy($criteria);
    }

    /**
     * Drops the entity from the loaded entities and detaches it: it can still be read, but not changed. The next load
     * of its row creates a new object. Use it for data that is not needed any more, such as a player that left.
     *
     * Nothing happens (and false is returned) when a finder handed the entity out after it was loaded or last saved:
     * somebody else is using it, for example a player who rejoined while the quit was being saved.
     *
     * @param E    $entity
     * @param bool $force drop unsent changes, and evict even while a write of the entity is in flight
     *
     * @return bool whether the entity was evicted
     * @throws LogicException if the entity has unsaved changes or a write in flight (call {@link save()} first, or
     *                        force it), is not stored, or this is a transaction repository
     * @throws DatabaseClosedException if the database is closed
     */
    public function evict(Entity $entity, bool $force = false) : bool{
        return $this->store->evict($entity, $force);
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
     * Starts a query for the entities that match a condition of the query DSL, such as
     * `$repo->where($repo->column("coins")->gt(100))->orderBy(...)->limit(10)->fetchAll()`. Like the finders, it waits
     * for the entity writes that are on their way and sends the ones that are waiting before it runs.
     *
     * @param Expression<bool> $condition built with {@link column()}, for example `$repo->column("coins")->gt(100)`
     *
     * @return EntityQuery<E>
     */
    public function where(Expression $condition) : EntityQuery{
        return new EntityQuery($this->store, $this->entityClass, $condition);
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
