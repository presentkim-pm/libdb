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

namespace kim\present\libdb\schema;

use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\DialectType;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SchemaMismatchException;
use kim\present\libdb\SqlException;

/**
 * Compares tables of the database with their definitions in code, and evolves them by adding columns.
 * Column names are compared case-insensitively, as MySQL does.
 */
final class SchemaInspector{
    private function __construct(){}

    /**
     * Returns the names of the columns that the table has in the database, in table order. Empty if it does not exist.
     *
     * @return Generator<mixed, mixed, mixed, list<string>>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public static function columns(QueryRunner $runner, Table $table) : Generator{
        $result = yield from $runner->run($runner->getDialect()->compileTableColumnsQuery($table->getName()));
        $names = [];
        foreach($result->rows as $row){
            $name = $row["name"] ?? null;
            if(is_string($name)){
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * Compares the type and the nullability of the columns that exist in the database and in the definition. It does not
     * throw and changes nothing: the start-up check of {@link create()} and {@link check()} still compares names only,
     * so that a table that worked before keeps working. Call this to find out about drift that the check cannot see.
     *
     * Types are compared by their base name (`VARCHAR(32)` against `VARCHAR`, so a different length is not reported)
     * and `INT` against `BIGINT` is. Primary key columns are not compared for nullability. A table that does not exist,
     * and columns that only one side has, give nothing here (see {@link check()}). On MariaDB a `JSON` column is
     * `LONGTEXT` and counts as equal.
     *
     * @return Generator<mixed, mixed, mixed, list<array{column: string, aspect: 'type'|'nullable', expected: string, actual: string}>>
     *                                                the column name as defined in code, what differs, and what the code and the database have (a base type name
     *                                                in upper case such as `VARCHAR`, or `NULL` / `NOT NULL`)
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public static function differences(QueryRunner $runner, Table $table) : Generator{
        $dialect = $runner->getDialect();
        $query = $dialect->getType() === DialectType::MYSQL
            ? new CompiledQuery(
                "SELECT COLUMN_NAME AS name, DATA_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS "
                . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION",
                [$table->getName()],
                QueryMode::SELECT
            )
            : $dialect->compileTableColumnsQuery($table->getName());
        $result = yield from $runner->run($query);
        $actual = [];
        foreach($result->rows as $row){
            $name = $row["name"] ?? null;
            $type = $row["type"] ?? null;
            if(!is_string($name) || !is_string($type)){
                continue;
            }
            $nullable = $dialect->getType() === DialectType::MYSQL
                ? strtoupper((string) ($row["nullable"] ?? "")) === "YES"
                : (int) ($row["notnull"] ?? 0) === 0;
            $actual[strtolower($name)] = [self::baseType($type), $nullable];
        }
        $differences = [];
        foreach($table->getColumns() as $column){
            $found = $actual[strtolower($column->getName())] ?? null;
            if($found === null){
                continue;
            }
            $expectedType = self::baseType($column->getType()->getSqlType($dialect));
            if($expectedType !== "" && !self::sameType($expectedType, $found[0])){
                $differences[] = ["column" => $column->getName(), "aspect" => "type", "expected" => $expectedType, "actual" => $found[0]];
            }
            if(!$column->isPrimaryKey() && $column->getType()->isNullable() !== $found[1]){
                $differences[] = [
                    "column" => $column->getName(),
                    "aspect" => "nullable",
                    "expected" => $column->getType()->isNullable() ? "NULL" : "NOT NULL",
                    "actual" => $found[1] ? "NULL" : "NOT NULL"
                ];
            }
        }
        return $differences;
    }

    /** `varchar(32)` and `VARCHAR` both give `VARCHAR`. */
    private static function baseType(string $type) : string{
        $paren = strpos($type, "(");
        return strtoupper(trim($paren === false ? $type : substr($type, 0, $paren)));
    }

    private static function sameType(string $expected, string $actual) : bool{
        return $expected === $actual
            // MariaDB has no JSON type: the column is LONGTEXT (with a CHECK)
            || ($expected === "JSON" && $actual === "LONGTEXT");
    }

    /**
     * Creates the table and its indexes if they do not exist, then checks that the columns of an existing table are
     * exactly the defined ones.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws SchemaMismatchException if the table exists with other columns
     */
    public static function create(QueryRunner $runner, Table $table) : Generator{
        foreach($runner->getDialect()->compileCreateTable($table) as $sql){
            yield from $runner->run(new CompiledQuery($sql, [], QueryMode::GENERIC));
        }
        yield from self::check($runner, $table);
    }

    /**
     * Throws if the columns of the table in the database differ from the definition. A table that does not exist
     * passes.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws SchemaMismatchException
     */
    public static function check(QueryRunner $runner, Table $table) : Generator{
        $actual = yield from self::columns($runner, $table);
        if($actual === []){
            return;
        }
        [$missing, $extra] = self::diff($table, $actual);
        if($missing !== [] || $extra !== []){
            throw new SchemaMismatchException(
                $table->getName(),
                array_map(static fn(Column $column) : string => $column->getName(), $missing),
                $extra,
                $missing !== []
                    ? "Add the columns with SchemaInspector::addMissingColumns() (for entities: addMissingColumns() of the repository), "
                    . "or migrate the table with Database::migrate()"
                    : "Drop the columns, or add them to the definition"
            );
        }
    }

    /**
     * Adds the columns that the definition has and the table lacks. Only columns that old rows can hold are added:
     * nullable ones, or ones with a default value.
     *
     * @return Generator<mixed, mixed, mixed, list<string>> the names of the added columns
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws SchemaMismatchException if a missing column cannot be added, or the table does not exist; nothing is
     *                                 changed in that case
     */
    public static function addMissingColumns(QueryRunner $runner, Table $table) : Generator{
        $actual = yield from self::columns($runner, $table);
        if($actual === []){
            throw new SchemaMismatchException(
                $table->getName(),
                array_map(static fn(Column $column) : string => $column->getName(), $table->getColumns()),
                [],
                "The table does not exist: create it first"
            );
        }
        [$missing] = self::diff($table, $actual);
        $refused = [];
        foreach($missing as $column){
            if(
                $column->isPrimaryKey()
                || $column->isUnique()
                || (!$column->getType()->isNullable() && !$column->hasDefault())
            ){
                $refused[] = $column->getName();
            }
        }
        if($refused !== []){
            throw new SchemaMismatchException(
                $table->getName(),
                $refused,
                [],
                "These columns cannot be added to an existing table: make them nullable or give them a default value, "
                . "or migrate the table with Database::migrate()"
            );
        }
        $added = [];
        foreach($missing as $column){
            yield from $runner->run(new CompiledQuery(
                $runner->getDialect()->compileAddColumn($table, $column),
                [],
                QueryMode::GENERIC
            ));
            $added[] = $column->getName();
        }
        return $added;
    }

    /**
     * @param list<string> $actual
     *
     * @return array{list<Column<covariant mixed>>, list<string>} the defined columns that are missing, the unknown columns
     */
    private static function diff(Table $table, array $actual) : array{
        $have = array_map(strtolower(...), $actual);
        $defined = [];
        $missing = [];
        foreach($table->getColumns() as $column){
            $key = strtolower($column->getName());
            $defined[$key] = true;
            if(!in_array($key, $have, true)){
                $missing[] = $column;
            }
        }
        $extra = [];
        foreach($actual as $name){
            if(!isset($defined[strtolower($name)])){
                $extra[] = $name;
            }
        }
        return [$missing, $extra];
    }
}
