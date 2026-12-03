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

namespace kim\present\libdb\query;

use Closure;
use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\SchemaInspector;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SchemaMismatchException;
use kim\present\libdb\SqlException;

/**
 * The query builder entry points, for classes that run queries: the database and its transactions. Each method only
 * creates a builder; nothing is sent until you run the builder (`fetchAll()`, `execute()`, ...).
 *
 * @phpstan-require-implements QueryRunner
 */
trait QueryBuilderTrait{
    /**
     * Starts a SELECT from the table.
     *
     * @param Expression<mixed> ...$columns the expressions to select; every column of $from if none is given
     */
    public function select(Table $from, Expression ...$columns) : SelectQuery{
        return new SelectQuery($this, $from, array_values($columns));
    }

    /**
     * Starts an INSERT of one row into the table: set the columns with `set()`, then `execute()` or `insertId()`.
     */
    public function insert(Table $table) : InsertQuery{
        return new InsertQuery($this, $table);
    }

    /**
     * Starts an INSERT that updates the existing row when the key already exists.
     *
     * @param Column<covariant mixed> ...$conflictKeys the columns that identify an existing row: they must be covered by
     *                                                 the primary key or a unique index
     *
     * @throws \InvalidArgumentException if no key column is given
     */
    public function upsert(Table $table, Column ...$conflictKeys) : UpsertQuery{
        return new UpsertQuery($this, $table, array_values($conflictKeys));
    }

    /**
     * Starts an INSERT of many rows, one per item.
     *
     * @template TItem
     * @param iterable<TItem>                 $items
     * @param Closure(InsertRow, TItem): void $mapper sets the columns of a row from an item
     * @return BatchInsertQuery<TItem>
     */
    public function batchInsert(Table $table, iterable $items, Closure $mapper) : BatchInsertQuery{
        return new BatchInsertQuery($this, $table, $items, $mapper);
    }

    /**
     * Starts an UPDATE of the table. It refuses to run without a `where()` (or an explicit `all()`), so that a
     * forgotten condition does not rewrite the table.
     */
    public function update(Table $table) : UpdateQuery{
        return new UpdateQuery($this, $table);
    }

    /**
     * Starts a DELETE from the table. It refuses to run without a `where()` (or an explicit `all()`), so that a
     * forgotten condition does not empty the table.
     */
    public function delete(Table $table) : DeleteQuery{
        return new DeleteQuery($this, $table);
    }

    /**
     * Creates the tables and their indexes if they do not exist yet. Tables that are referenced by foreign keys
     * must come before the tables that reference them. A table that already exists must have exactly the defined
     * columns.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws SchemaMismatchException if an existing table has other columns than defined
     */
    public function createMissing(Table ...$tables) : Generator{
        foreach($tables as $table){
            yield from SchemaInspector::create($this, $table);
        }
    }
}
