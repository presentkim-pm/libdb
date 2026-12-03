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

/** Builds and runs an INSERT of one row. Create it with `$db->insert($table)`. */
final class InsertQuery{
    /** @var array<string, Expression<mixed>> */
    private array $values = [];
    private bool $orIgnore = false;

    /** @internal use `$db->insert()` */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly Table $table
    ){}

    /**
     * Sets the value of a column. Setting a column again replaces its value.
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
     * Skips the row instead of failing when it violates a unique constraint (`INSERT OR IGNORE` on SQLite, `INSERT
     * IGNORE` on MySQL). On MySQL `INSERT IGNORE` also turns other errors, such as a value that is too long, into
     * warnings.
     *
     * @return $this
     */
    public function orIgnore() : self{
        $this->orIgnore = true;
        return $this;
    }

    /**
     * Compiles the query without running it. With no value set it inserts a row of defaults.
     */
    public function compile() : CompiledQuery{
        $dialect = $this->runner->getDialect();
        $params = new ParamBag();
        $sql = $dialect->compileInsertPrefix($this->orIgnore) . " " . $dialect->quoteIdentifier($this->table->getName());
        if($this->values === []){
            $sql .= " " . $dialect->compileEmptyInsertValues();
        }else{
            $names = [];
            $values = [];
            foreach($this->values as $name => $value){
                $names[] = $dialect->quoteIdentifier($name);
                $values[] = $value->compile($dialect, $params);
            }
            $sql .= " (" . implode(", ", $names) . ") VALUES (" . implode(", ", $values) . ")";
        }
        return new CompiledQuery($sql, $params->toArray(), QueryMode::INSERT);
    }

    /**
     * Runs the query and returns the number of inserted rows (0 if `orIgnore()` skipped the row).
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function execute() : Generator{
        $result = yield from $this->runner->run($this->compile());
        return $result->affectedRows;
    }

    /**
     * Runs the query and returns the id generated for the row, or 0 if the table has no generated id or the row was
     * skipped by `orIgnore()`.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function insertId() : Generator{
        $result = yield from $this->runner->run($this->compile());
        return $result->insertId ?? 0;
    }
}
