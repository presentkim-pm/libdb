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
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\OrderBy;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\SqlException;
use LogicException;

/**
 * A query for the entities of one repository that the finders cannot express: any condition of the query DSL, order,
 * limit and offset. Start it with `$repo->where($repo->column("coins")->gt(100))`. Like the finders it sees the
 * changes you made before it runs, and it returns the objects that are already loaded.
 *
 * The query is lazy, like every query of the DSL: nothing runs until you `yield from` one of its terminals.
 *
 * @template E of Entity
 */
final class EntityQuery{
    /** @var list<Expression<mixed>|OrderBy> */
    private array $order = [];
    private ?int $limit = null;
    private int $offset = 0;

    /**
     * @internal use {@link EntityRepository::where()}
     *
     * @param class-string<E>  $entityClass
     * @param Expression<bool> $condition
     */
    public function __construct(
        private readonly EntityStore $store,
        private readonly string $entityClass,
        private readonly Expression $condition
    ){}

    /**
     * Sorts the entities. Expressions without a direction sort ascending.
     *
     * @param Expression<mixed>|OrderBy ...$terms
     *
     * @return $this
     */
    public function orderBy(Expression|OrderBy ...$terms) : self{
        array_push($this->order, ...$terms);
        return $this;
    }

    /**
     * Returns at most this many entities.
     *
     * @return $this
     * @throws InvalidArgumentException if the limit is negative
     */
    public function limit(int $limit) : self{
        if($limit < 0){
            throw new InvalidArgumentException("The limit must not be negative");
        }
        $this->limit = $limit;
        return $this;
    }

    /**
     * Skips this many entities.
     *
     * @return $this
     * @throws InvalidArgumentException if the offset is negative
     */
    public function offset(int $offset) : self{
        if($offset < 0){
            throw new InvalidArgumentException("The offset must not be negative");
        }
        $this->offset = $offset;
        return $this;
    }

    /**
     * Runs the query and returns the matching entities.
     *
     * @return Generator<mixed, mixed, mixed, list<E>>
     * @throws SqlException if the query fails
     * @throws DatabaseClosedException if the database is closed
     */
    public function fetchAll() : Generator{
        return $this->narrowAll(yield from $this->store->fetchEntities($this->build($this->limit)));
    }

    /**
     * Runs the query and returns the first matching entity, or null.
     *
     * @return Generator<mixed, mixed, mixed, E|null>
     * @throws SqlException if the query fails
     * @throws DatabaseClosedException if the database is closed
     */
    public function fetchOne() : Generator{
        $found = yield from $this->store->fetchEntities($this->build(1));
        return isset($found[0]) ? $this->narrow($found[0]) : null;
    }

    /**
     * Counts the matching rows. The limit and the offset are not applied.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the query fails
     * @throws DatabaseClosedException if the database is closed
     */
    public function count() : Generator{
        return yield from $this->store->countQuery($this->store->query()->where($this->condition));
    }

    private function build(?int $limit) : SelectQuery{
        $query = $this->store->query()->where($this->condition);
        if($this->order !== []){
            $query->orderBy(...$this->order);
        }
        if($limit !== null || $this->offset > 0){
            $query->limit($limit ?? PHP_INT_MAX, $this->offset);
        }
        return $query;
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
