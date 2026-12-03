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
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\ParamBag;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SqlException;

/** Builds and runs an UPDATE. Create it with `$db->update($table)`. */
final class UpdateQuery{
    use WhereTrait;

    /** @var array<string, Expression<mixed>> */
    private array $values = [];
    private bool $all = false;

    /** @internal use `$db->update()` */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly Table $table
    ){}

    /**
     * Sets a column to a value or to an expression of the row's columns, such as `$coins->plus(10)`.
     *
     * @template T
     * @template V of T
     * @param Column<T>       $column
     * @param V|Expression<V> $value
     * @return $this
     * @throws \InvalidArgumentException if the value does not have the PHP type of the column
     */
    public function set(Column $column, mixed $value) : self{
        $this->values[$column->getName()] = $column->wrap($value);
        return $this;
    }

    /**
     * Allows the query to update every row of the table when it has no condition.
     *
     * @return $this
     */
    public function all() : self{
        $this->all = true;
        return $this;
    }

    /**
     * Compiles the query without running it.
     *
     * @throws \LogicException if there is nothing to set, or no condition and {@link all()} was not called
     */
    public function compile() : CompiledQuery{
        if($this->values === []){
            throw new \LogicException("An update needs at least one column to set");
        }
        $dialect = $this->runner->getDialect();
        $params = new ParamBag();
        $assignments = [];
        foreach($this->values as $name => $value){
            $assignments[] = $dialect->quoteIdentifier($name) . " = " . $value->compile($dialect, $params);
        }
        $where = $this->compileWhere($dialect, $params);
        if($where === "" && !$this->all){
            throw new \LogicException("Refusing to update every row of " . $this->table->getName() . ": add a where() or call all()");
        }
        $sql = "UPDATE " . $dialect->quoteIdentifier($this->table->getName()) . " SET " . implode(", ", $assignments) . $where;
        return new CompiledQuery($sql, $params->toArray(), QueryMode::CHANGE);
    }

    /**
     * Runs the query and returns the number of affected rows.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws \LogicException see {@link compile()}
     */
    public function execute() : Generator{
        $result = yield from $this->runner->run($this->compile());
        return $result->affectedRows;
    }
}
