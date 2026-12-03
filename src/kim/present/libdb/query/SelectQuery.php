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
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\Op;
use kim\present\libdb\expr\OrderBy;
use kim\present\libdb\expr\ParamBag;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\schema\Table;
use kim\present\libdb\schema\type\IntegerType;
use kim\present\libdb\SqlException;

/**
 * Builds and runs a SELECT. Create it with `$db->select($table, ...$columns)`; every builder method returns the same
 * query, so calls chain, and nothing is sent until you run it with `fetchAll()`, `fetchOne()`, `fetchValue()`,
 * `count()` or `exists()`. Rows come back as {@link ResultRow}s, read with the expressions you selected.
 *
 * Every value in a condition is a bound parameter. A condition on a column without an index scans the whole table.
 */
final class SelectQuery{
    use WhereTrait;

    /** @var list<Expression<mixed>> */
    private array $columns;
    /** @var list<array{string, Table, Expression<bool>}> */
    private array $joins = [];
    /** @var list<Expression<mixed>> */
    private array $groupBy = [];
    /** @var Expression<bool>|null */
    private ?Expression $having = null;
    /** @var list<OrderBy> */
    private array $orderBy = [];
    private ?int $limit = null;
    private int $offset = 0;
    private bool $distinct = false;
    private bool $forUpdate = false;

    /**
     * @internal use `$db->select()`
     *
     * @param list<Expression<mixed>> $columns the expressions to select, or empty to select every column of $from
     */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly Table $from,
        array $columns = []
    ){
        $this->columns = $columns === [] ? $from->getColumns() : $columns;
    }

    /**
     * Adds an INNER JOIN: only the rows that have a match in the joined table are kept. Joins are added in the order
     * of the calls.
     *
     * @param Expression<bool> $on the join condition, such as `$orders->userId->eq($users->id)`
     * @return $this
     */
    public function innerJoin(Table $table, Expression $on) : self{
        $this->joins[] = ["INNER JOIN", $table, $on];
        return $this;
    }

    /**
     * Adds a LEFT JOIN: rows of the main table without a match are kept. Columns of the joined table are NULL on rows
     * without a match, so read them as nullable.
     *
     * @param Expression<bool> $on the join condition, such as `$orders->userId->eq($users->id)`
     * @return $this
     */
    public function leftJoin(Table $table, Expression $on) : self{
        $this->joins[] = ["LEFT JOIN", $table, $on];
        return $this;
    }

    /**
     * Groups the rows by the expressions, for aggregates such as `$col->sum()`. Calling it again adds expressions.
     *
     * @param Expression<mixed> ...$expressions
     * @return $this
     */
    public function groupBy(Expression ...$expressions) : self{
        array_push($this->groupBy, ...$expressions);
        return $this;
    }

    /**
     * Only keeps the groups for which the condition is true. Calling it again adds a condition that must hold too.
     *
     * @param Expression<bool> $condition
     * @return $this
     */
    public function having(Expression $condition) : self{
        $this->having = $this->having === null ? $condition : Op::and($this->having, $condition);
        return $this;
    }

    /**
     * Sorts the rows by the terms, in the order given. Expressions without a direction sort ascending. Calling it again
     * adds terms after the earlier ones. Without an index on the sort column the database sorts the whole result.
     *
     * @param Expression<mixed>|OrderBy ...$terms
     * @return $this
     */
    public function orderBy(Expression|OrderBy ...$terms) : self{
        foreach($terms as $term){
            $this->orderBy[] = $term instanceof OrderBy ? $term : $term->asc();
        }
        return $this;
    }

    /**
     * Returns at most $limit rows, after skipping $offset rows. A large offset still reads the skipped rows; without an
     * ORDER BY the database may return rows in any order.
     *
     * @return $this
     * @throws \InvalidArgumentException if the limit or the offset is negative
     */
    public function limit(int $limit, int $offset = 0) : self{
        if($limit < 0 || $offset < 0){
            throw new \InvalidArgumentException("Limit and offset must not be negative");
        }
        $this->limit = $limit;
        $this->offset = $offset;
        return $this;
    }

    /**
     * Removes duplicate rows from the result (`SELECT DISTINCT`): rows whose selected values are all equal.
     *
     * @return $this
     */
    public function distinct() : self{
        $this->distinct = true;
        return $this;
    }

    /**
     * Locks the selected rows until the end of the transaction (`FOR UPDATE`), so that a read-modify-write inside
     * `$db->transaction()` cannot be interleaved with another writer. Does nothing on SQLite, where the transaction
     * already holds the write lock of the whole database. Outside a transaction the lock is released at once.
     *
     * @return $this
     */
    public function forUpdate() : self{
        $this->forUpdate = true;
        return $this;
    }

    /**
     * Compiles the query without running it, to see its SQL and parameters.
     *
     * @throws \InvalidArgumentException if a value in a condition does not fit
     */
    public function compile() : CompiledQuery{
        return $this->compileSelect($this->limit, false);
    }

    /**
     * Runs the query and returns every row.
     *
     * @return Generator<mixed, mixed, mixed, list<ResultRow>>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function fetchAll() : Generator{
        $result = yield from $this->runner->run($this->compile());
        return $this->toRows($result->rows);
    }

    /**
     * Runs the query with a limit of one row and returns that row, or null if there is none.
     *
     * @return Generator<mixed, mixed, mixed, ResultRow|null>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function fetchOne() : Generator{
        $result = yield from $this->runner->run($this->compileSelect(1, false));
        return $this->toRows($result->rows)[0] ?? null;
    }

    /**
     * Runs the query with a limit of one row and returns one value of that row, converted to its PHP type: the first
     * selected expression, or the given one. Null if there is no row. Meant for single-value queries such as
     * `select($u, $u->coins->max())`.
     *
     * @template T = mixed
     *
     * @param Expression<T>|null $column a selected expression, the first one if null
     *
     * @return Generator<mixed, mixed, mixed, T|null>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws \InvalidArgumentException if the expression was not selected or has no result type
     */
    public function fetchValue(?Expression $column = null) : Generator{
        $row = yield from $this->fetchOne();
        if($row === null){
            return null;
        }
        return $row->get($column ?? $this->columns[0]);
    }

    /**
     * Returns how many rows the query returns. A limit and offset of the query are applied before counting.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function count() : Generator{
        $dialect = $this->runner->getDialect();
        $params = new ParamBag();
        $sql = "SELECT COUNT(*) AS c0 FROM (" . $this->buildSelect($dialect, $params, $this->limit, false, false) . ") AS t";
        $result = yield from $this->runner->run(new CompiledQuery($sql, $params->toArray(), QueryMode::SELECT));
        return (new IntegerType(true))->fromDatabase($result->rows[0]["c0"] ?? 0);
    }

    /**
     * Returns whether the query returns at least one row.
     *
     * @return Generator<mixed, mixed, mixed, bool>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function exists() : Generator{
        $result = yield from $this->runner->run($this->compileSelect(1, true));
        return $result->rows !== [];
    }

    private function compileSelect(?int $limit, bool $existsOnly) : CompiledQuery{
        $params = new ParamBag();
        $sql = $this->buildSelect($this->runner->getDialect(), $params, $limit, $existsOnly, true);
        return new CompiledQuery($sql, $params->toArray(), QueryMode::SELECT);
    }

    /**
     * @param bool $existsOnly select a constant instead of the columns and skip sorting
     * @param bool $lock       whether FOR UPDATE may be added
     */
    private function buildSelect(Dialect $dialect, ParamBag $params, ?int $limit, bool $existsOnly, bool $lock) : string{
        $select = [];
        if($existsOnly){
            $select[] = "1 AS c0";
        }else{
            foreach($this->columns as $index => $column){
                $select[] = $column->compile($dialect, $params) . " AS c" . $index;
            }
        }
        $sql = "SELECT " . ($this->distinct ? "DISTINCT " : "") . implode(", ", $select)
            . " FROM " . $dialect->quoteIdentifier($this->from->getName());

        foreach($this->joins as [$keyword, $table, $on]){
            $sql .= " " . $keyword . " " . $dialect->quoteIdentifier($table->getName()) . " ON " . $on->compile($dialect, $params);
        }
        $sql .= $this->compileWhere($dialect, $params);
        if($this->groupBy !== []){
            $groups = [];
            foreach($this->groupBy as $expression){
                $groups[] = $expression->compile($dialect, $params);
            }
            $sql .= " GROUP BY " . implode(", ", $groups);
        }
        if($this->having !== null){
            $sql .= " HAVING " . $this->having->compile($dialect, $params);
        }
        if($this->orderBy !== [] && !$existsOnly){
            $terms = [];
            foreach($this->orderBy as $term){
                $terms[] = $term->expression->compile($dialect, $params) . ($term->descending ? " DESC" : " ASC");
            }
            $sql .= " ORDER BY " . implode(", ", $terms);
        }
        if($limit !== null){
            $sql .= " LIMIT " . $limit . ($this->offset > 0 ? " OFFSET " . $this->offset : "");
        }
        if($this->forUpdate && $lock){
            $sql .= $dialect->compileForUpdate();
        }
        return $sql;
    }

    /**
     * @param list<array<string, int|float|string|null>> $rows
     * @return list<ResultRow>
     */
    private function toRows(array $rows) : array{
        return array_map(fn(array $row) : ResultRow => new ResultRow($this->columns, $row), $rows);
    }
}
