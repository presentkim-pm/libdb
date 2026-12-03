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

use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\expr\ExcludedExpression;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\ParamBag;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SqlException;

/**
 * Builds and runs an INSERT that updates the existing row instead when the key already exists.
 * Create it with `$db->upsert($table, ...$keyColumns)`. The key columns must be covered by a primary key or unique index.
 */
final class UpsertQuery{
    /** @var array<string, Column<covariant mixed>> */
    private array $columns = [];
    /** @var array<string, Expression<mixed>> */
    private array $values = [];
    /** @var array<string, Expression<mixed>> */
    private array $updates = [];

    /**
     * @internal use `$db->upsert()`
     *
     * @param list<Column<covariant mixed>> $conflictKeys
     */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly Table $table,
        private readonly array $conflictKeys
    ){
        if($conflictKeys === []){
            throw new \InvalidArgumentException("An upsert needs at least one key column");
        }
    }

    /**
     * Sets the value of a column of the inserted row. On conflict, every column that is not a key is updated to this value
     * unless {@link update()} gives it another expression.
     *
     * @template T
     * @template V of T
     * @param Column<T>       $column
     * @param V|Expression<V> $value
     * @return $this
     * @throws \InvalidArgumentException if the value does not have the PHP type of the column
     */
    public function set(Column $column, mixed $value) : self{
        $this->columns[$column->getName()] = $column;
        $this->values[$column->getName()] = $column->wrap($value);
        return $this;
    }

    /**
     * Overrides what a column is updated to when the key already exists, for example `$column->plus(1)` or
     * `Op::excluded($column)->plus($column)`.
     *
     * @template T
     * @template V of T
     * @param Column<T>       $column
     * @param V|Expression<V> $value
     * @return $this
     * @throws \InvalidArgumentException if the value does not have the PHP type of the column
     */
    public function update(Column $column, mixed $value) : self{
        $this->updates[$column->getName()] = $column->wrap($value);
        return $this;
    }

    /**
     * Compiles the query without running it: `INSERT ... ON CONFLICT (...) DO UPDATE` on SQLite, `INSERT ... ON
     * DUPLICATE KEY UPDATE` on MySQL.
     *
     * @throws \LogicException if no value was set
     */
    public function compile() : CompiledQuery{
        if($this->values === []){
            throw new \LogicException("An upsert needs at least one value");
        }
        $dialect = $this->runner->getDialect();
        $params = new ParamBag();

        $names = [];
        $values = [];
        foreach($this->values as $name => $value){
            $names[] = $dialect->quoteIdentifier($name);
            $values[] = $value->compile($dialect, $params);
        }
        $sql = $dialect->compileInsertPrefix(false) . " " . $dialect->quoteIdentifier($this->table->getName())
            . " (" . implode(", ", $names) . ") VALUES (" . implode(", ", $values) . ")";

        $keyNames = array_map(static fn(Column $column) : string => $column->getName(), $this->conflictKeys);
        $updates = $this->updates;
        foreach($this->columns as $name => $column){
            if(!isset($updates[$name]) && !in_array($name, $keyNames, true)){
                $updates[$name] = new ExcludedExpression($column);
            }
        }
        $assignments = [];
        foreach($updates as $name => $update){
            $assignments[] = $dialect->quoteIdentifier($name) . " = " . $update->compile($dialect, $params);
        }
        $sql .= $dialect->compileUpsertClause($this->conflictKeys, implode(", ", $assignments));
        return new CompiledQuery($sql, $params->toArray(), QueryMode::CHANGE);
    }

    /**
     * Runs the query and returns the number of affected rows.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function execute() : Generator{
        $result = yield from $this->runner->run($this->compile());
        return $result->affectedRows;
    }
}
