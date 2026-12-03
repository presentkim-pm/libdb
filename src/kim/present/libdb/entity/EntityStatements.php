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

use kim\present\libdb\CompiledQuery;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\query\InsertQuery;
use kim\present\libdb\query\SelectQuery;
use kim\present\libdb\query\UpdateQuery;
use kim\present\libdb\schema\type\ColumnType;

/**
 * The SQL of the statements that an entity class needs over and over, built once per shape: the UPDATE of a set of
 * changed columns, the SELECT by id and the INSERT of a set of columns. Only the parameters are built per entity.
 *
 * @internal
 */
final class EntityStatements{
    /** Most rows of one multi-row INSERT. */
    private const int INSERT_ROWS = 500;
    /** Most parameters of one multi-row INSERT, below the limit of SQLite (32766) and MySQL (65535). */
    private const int INSERT_PARAMS = 30000;
    /** Most entities of one grouped UPDATE. */
    public const int UPDATE_GROUP = 200;
    /** The most shapes of one kind that are remembered. */
    private const int MAX_SHAPES = 512;

    private readonly Dialect $dialect;
    /** @var array<string, ColumnType<mixed>> property name => column type, to avoid walking to it for every value */
    private readonly array $types;
    /** @var ColumnType<mixed> */
    private readonly ColumnType $idType;
    private ?string $selectSql = null;
    /** @var array<string, string> changed property names => SQL */
    private array $updates = [];
    /** @var array<string, array{string, string}> inserted property names => head, row placeholder */
    private array $inserts = [];

    public function __construct(
        private readonly EntityMetadata $meta,
        private readonly QueryRunner $runner
    ){
        $this->dialect = $runner->getDialect();
        $types = [];
        foreach($meta->properties as $name => $property){
            $types[$name] = $property->column->getType();
        }
        $this->types = $types;
        $this->idType = $meta->id->column->getType();
    }

    /** The SELECT of the row with the id. */
    public function selectById(int|string $id) : CompiledQuery{
        $param = $this->meta->id->column->getType()->toDatabase($id);
        if($this->selectSql === null){
            $query = (new SelectQuery($this->runner, $this->meta->table, $this->meta->table->getColumns()))
                ->where($this->meta->id->column->eq($id))
                ->limit(1)
                ->compile();
            if($query->params !== [$param]){
                return $query;
            }
            $this->selectSql = $query->sql;
        }
        return new CompiledQuery($this->selectSql, [$param], QueryMode::SELECT);
    }

    /**
     * Sorts changed values into declaration order, which is the order of the columns of the cached statements.
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    public function sortChanges(array $changes) : array{
        if(count($changes) < 2){
            return $changes;
        }
        // the keys of the order map come in declaration order, and array_replace keeps the order of its first array
        return array_replace(array_intersect_key($this->meta->order, $changes), $changes);
    }

    /**
     * The UPDATE of the changed properties of one row.
     *
     * @param array<string, mixed> $changes property name => value, sorted by {@link sortChanges()}
     * @param string|null          $key     the names of the changes joined by a comma, if the caller has it already
     */
    public function update(array $changes, int|string $id, ?string $key = null) : CompiledQuery{
        $key ??= implode(",", array_keys($changes));
        $params = $this->params($changes);
        $params[] = $this->idType->toDatabase($id);
        $sql = $this->updates[$key] ?? null;
        if($sql === null){
            $query = new UpdateQuery($this->runner, $this->meta->table);
            foreach($changes as $name => $value){
                $query->set($this->meta->properties[$name]->column, $value);
            }
            $compiled = $query->where($this->meta->id->column->eq($id))->compile();
            if($compiled->params !== $params){
                return $compiled;
            }
            if(count($this->updates) >= self::MAX_SHAPES){
                $this->updates = [];
            }
            $this->updates[$key] = $sql = $compiled->sql;
        }
        return new CompiledQuery($sql, $params, QueryMode::CHANGE);
    }

    /**
     * Whether rows that changed these properties may share one `CASE` UPDATE. JSON and binary columns are left out:
     * a CASE turns their values into a plain string expression, which the server may not accept for them.
     *
     * @param list<string> $names
     */
    public function canGroup(array $names) : bool{
        foreach($names as $name){
            $property = $this->meta->properties[$name];
            $sqlType = strtoupper($property->column->getType()->getSqlType($this->dialect));
            if($property->isJson() || str_contains($sqlType, "BLOB") || str_contains($sqlType, "JSON")){
                return false;
            }
        }
        return true;
    }

    /**
     * One UPDATE for several rows that changed the same properties: `SET c = CASE id WHEN ? THEN ? ... END WHERE id IN
     * (...)`.
     *
     * @param list<string>                                       $names the changed properties, in declaration order
     * @param list<array{int|string, array<string, mixed>}> $rows  the id and the changes of each row
     */
    public function updateMany(array $names, array $rows) : CompiledQuery{
        $dialect = $this->dialect;
        $idType = $this->meta->id->column->getType();
        $idName = $dialect->quoteIdentifier($this->meta->id->column->getName());
        $when = " WHEN ? THEN ?";
        $assignments = [];
        $params = [];
        foreach($names as $name){
            $property = $this->meta->properties[$name];
            $assignments[] = $dialect->quoteIdentifier($property->column->getName()) . " = CASE " . $idName
                . str_repeat($when, count($rows)) . " END";
            foreach($rows as [$id, $changes]){
                $params[] = $idType->toDatabase($id);
                $params[] = $property->column->getType()->toDatabase($changes[$name] ?? null);
            }
        }
        foreach($rows as [$id]){
            $params[] = $idType->toDatabase($id);
        }
        $sql = "UPDATE " . $dialect->quoteIdentifier($this->meta->table->getName()) . " SET "
            . implode(", ", $assignments) . " WHERE " . $idName . " IN ("
            . implode(", ", array_fill(0, count($rows), "?")) . ")";
        return new CompiledQuery($sql, $params, QueryMode::CHANGE);
    }

    /**
     * The INSERT of one row.
     *
     * @param array<string, mixed> $values property name => value
     */
    public function insertOne(array $values) : CompiledQuery{
        if($values === []){
            return (new InsertQuery($this->runner, $this->meta->table))->compile();
        }
        [$head, $placeholders] = $this->insertShape(array_keys($values));
        return new CompiledQuery($head . $placeholders, $this->params($values), QueryMode::INSERT);
    }

    /**
     * The INSERTs of several rows that set the same properties, as many statements as the limits need.
     *
     * @param list<string>                      $names property names
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{CompiledQuery, int}> each statement and the number of rows it inserts
     */
    public function insertMany(array $names, array $rows) : array{
        [$head, $placeholders] = $this->insertShape($names);
        $size = max(1, min(self::INSERT_ROWS, intdiv(self::INSERT_PARAMS, max(1, count($names)))));
        $statements = [];
        foreach(array_chunk($rows, $size) as $chunk){
            $params = [];
            foreach($chunk as $row){
                foreach($names as $name){
                    $params[] = $this->meta->properties[$name]->column->getType()->toDatabase($row[$name] ?? null);
                }
            }
            $statements[] = [
                new CompiledQuery(
                    $head . implode(", ", array_fill(0, count($chunk), $placeholders)),
                    $params,
                    QueryMode::INSERT
                ),
                count($chunk)
            ];
        }
        return $statements;
    }

    /**
     * @param list<string> $names
     *
     * @return array{string, string} the SQL up to VALUES, and the placeholders of one row
     */
    private function insertShape(array $names) : array{
        $key = implode(",", $names);
        if(!isset($this->inserts[$key])){
            if(count($this->inserts) >= self::MAX_SHAPES){
                $this->inserts = [];
            }
            $columns = [];
            foreach($names as $name){
                $columns[] = $this->dialect->quoteIdentifier($this->meta->properties[$name]->column->getName());
            }
            $this->inserts[$key] = [
                $this->dialect->compileInsertPrefix(false) . " " . $this->dialect->quoteIdentifier($this->meta->table->getName())
                    . " (" . implode(", ", $columns) . ") VALUES ",
                "(" . implode(", ", array_fill(0, count($names), "?")) . ")"
            ];
        }
        return $this->inserts[$key];
    }

    /**
     * @param array<string, mixed> $values property name => value
     *
     * @return list<int|float|string|null>
     */
    private function params(array $values) : array{
        $params = [];
        foreach($values as $name => $value){
            $params[] = $this->types[$name]->toDatabase($value);
        }
        return $params;
    }
}
