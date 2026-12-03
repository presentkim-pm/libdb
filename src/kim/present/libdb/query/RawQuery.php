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
use InvalidArgumentException;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\DialectType;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;

/**
 * A hand-written SQL statement. Parameters are either named (`:name`) or positional (`?`), never both.
 * Named parameters are rewritten to `?` when the query is created, so the same name may appear several times.
 *
 * A list as the value of a parameter expands to a parenthesized list of placeholders, so write `WHERE id IN :ids`
 * (without parentheses) and pass `["ids" => [1, 2, 3]]`: it is sent as `WHERE id IN (?, ?, ?)`. An empty list becomes
 * `(NULL)`, so `IN :ids` matches nothing, and `NOT IN :ids` matches nothing either (NOT IN NULL is never true): check
 * for an empty list first when that matters. A statement takes at most 65535 placeholders on MySQL, 32766 on SQLite 3.32 and newer and 999 on older SQLite; libdb does not split a longer list.
 */
final class RawQuery{
    private readonly string $sql;
    /** @var list<int|float|string|null> */
    private readonly array $params;

    /**
     * @internal use `$db->raw()` or `$tx->raw()`
     *
     * @param array<int|string, int|float|string|bool|null|list<int|float|string|bool|null>> $arguments a list for `?` placeholders, a map for
     *                                                                                          `:name`
     * @param bool $ignoreUnused whether entries of a `:name` map that the SQL does not use are skipped, which is what
     *                           the named queries need, as one set of variables serves every statement of a query
     *
     * @throws InvalidArgumentException if placeholders and parameters do not match, or both styles are mixed
     */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly string $source,
        private readonly array $arguments = [],
        private readonly bool $ignoreUnused = false
    ){
        [$this->sql, $this->params] = self::bind(
            $source,
            $arguments,
            $runner->getDialect()->getType() === DialectType::MYSQL,
            $ignoreUnused
        );
    }

    /**
     * Returns the same query bound to another runner, such as the {@link \kim\present\libdb\Transaction} of a
     * transaction body: `$tx->named(...)` does not exist, but `$db->named(...)->using($tx)` does the same.
     */
    public function using(QueryRunner $runner) : self{
        return new self($runner, $this->source, $this->arguments, $this->ignoreUnused);
    }

    /**
     * Creates the query from SQL that may differ per dialect.
     *
     * @internal use `$db->raw()` or `$tx->raw()`
     *
     * @param string|array<string, string>                  $sql    one SQL for every dialect, or a map keyed by
     *                                                              dialect name (`sqlite`, `mysql`)
     * @param array<int|string, int|float|string|bool|null|list<int|float|string|bool|null>> $params
     *
     * @throws InvalidArgumentException if the map has no entry for the dialect of the runner
     */
    public static function create(QueryRunner $runner, string|array $sql, array $params = []) : self{
        if(is_string($sql)){
            return new self($runner, $sql, $params);
        }
        $type = $runner->getDialect()->getType();
        $picked = $sql[$type->value] ?? throw new InvalidArgumentException("No SQL given for dialect \"$type->value\"");
        return new self($runner, $picked, $params);
    }

    /** Returns the SQL with `?` placeholders, as it will be sent to the database. */
    public function getSql() : string{
        return $this->sql;
    }

    /**
     * Returns the values bound to the placeholders in order.
     *
     * @return list<int|float|string|null>
     */
    public function getParams() : array{
        return $this->params;
    }

    /**
     * Runs the query and returns all rows.
     *
     * @return Generator<mixed, mixed, mixed, list<array<string, int|float|string|null>>>
     * @throws \kim\present\libdb\SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function fetchAll() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::SELECT));
        return $result->rows;
    }

    /**
     * Runs the query and returns the first row, or null if there is none. The SQL is not changed, so add a LIMIT
     * yourself if the query may return many rows.
     *
     * @return Generator<mixed, mixed, mixed, array<string, int|float|string|null>|null>
     * @throws \kim\present\libdb\SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function fetchOne() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::SELECT));
        return $result->rows[0] ?? null;
    }

    /**
     * Runs an UPDATE, DELETE or similar statement and returns the number of affected rows.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws \kim\present\libdb\SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function execute() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::CHANGE));
        return $result->affectedRows;
    }

    /**
     * Runs the query and returns the first column of the first row, or null if there is no row (or the value is NULL).
     * Handy for `SELECT COUNT(*) ...` and `SELECT MAX(x) ...`.
     *
     * @return Generator<mixed, mixed, mixed, int|float|string|null>
     * @throws \kim\present\libdb\SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function fetchValue() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::SELECT));
        $row = $result->rows[0] ?? null;
        return $row === null ? null : (array_values($row)[0] ?? null);
    }

    /**
     * Runs an INSERT statement and returns the generated id (0 if no row was inserted).
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws \kim\present\libdb\SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function insertId() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::INSERT));
        return $result->insertId ?? 0;
    }

    /**
     * Runs a statement whose result does not matter, such as DDL.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws \kim\present\libdb\SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     */
    public function run() : Generator{
        yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::GENERIC));
    }

    /**
     * @param array<int|string, int|float|string|bool|null|list<int|float|string|bool|null>> $params
     *
     * @return array{string, list<int|float|string|null>}
     */
    private static function bind(string $sql, array $params, bool $mysql, bool $ignoreUnused = false) : array{
        $length = strlen($sql);
        /** @var list<string|null> $segments SQL text, and null where a placeholder was */
        $segments = [];
        $text = "";
        /** @var list<string> $names named placeholders in order of appearance */
        $names = [];
        $positional = 0;
        $i = 0;
        while($i < $length){
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? "";
            $end = SqlScanner::skipLiteral($sql, $i, $mysql);
            if($end !== null){
                $text .= substr($sql, $i, $end - $i);
                $i = $end;
            }elseif($char === ":" && $next === ":"){
                $text .= "::";
                $i += 2;
            }elseif($char === ":" && preg_match('/\G[A-Za-z0-9_]+/', $sql, $match, 0, $i + 1) === 1){
                $names[] = $match[0];
                $segments[] = $text;
                $segments[] = null;
                $text = "";
                $i += 1 + strlen($match[0]);
            }elseif($char === "?"){
                ++$positional;
                $segments[] = $text;
                $segments[] = null;
                $text = "";
                ++$i;
            }else{
                $text .= $char;
                ++$i;
            }
        }
        $segments[] = $text;

        if(count($names) > 0 && $positional > 0){
            throw new InvalidArgumentException("Named (:name) and positional (?) parameters cannot be mixed");
        }

        /** @var list<int|float|string|bool|null|list<int|float|string|bool|null>> $ordered one value per placeholder */
        $ordered = [];
        if(count($names) > 0){
            if(array_is_list($params) && count($params) > 0){
                throw new InvalidArgumentException(
                    "The SQL uses named placeholders (" . implode(", ", array_map(static fn(string $name) : string => ":" . $name, array_values(array_unique($names))))
                    . "), so pass a map such as [\"" . $names[0] . "\" => value], not a list"
                );
            }
            foreach($names as $name){
                $ordered[] = array_key_exists($name, $params) ? $params[$name] : (
                    array_key_exists(":$name", $params) ? $params[":$name"] : throw new InvalidArgumentException(
                        "Missing value for parameter :$name"
                    )
                );
            }
        }elseif($ignoreUnused && $positional === 0){
            $ordered = [];
        }else{
            if(!array_is_list($params)){
                throw new InvalidArgumentException(
                    ($positional > 0
                        ? "The SQL uses ? placeholders, so pass a list of $positional values"
                        : "The SQL has no placeholders, so pass no parameters")
                    . ", not a map (keys: " . implode(", ", array_map(strval(...), array_slice(array_keys($params), 0, 5))) . ")"
                    . ($positional === 0 ? "; did you mean :name placeholders?" : "")
                );
            }
            if(count($params) !== $positional){
                throw new InvalidArgumentException(
                    "Expected a list of $positional values for the ? placeholders, got " . count($params)
                );
            }
            $ordered = $params;
        }

        $out = "";
        $bound = [];
        $slot = 0;
        foreach($segments as $segment){
            if($segment !== null){
                $out .= $segment;
                continue;
            }
            $value = $ordered[$slot++];
            if(!is_array($value)){
                $out .= "?";
                $bound[] = self::toScalar($value);
                continue;
            }
            //a list expands to a parenthesized list of placeholders, like libasynql's `list:` variables: `x IN :ids`
            //becomes `x IN (?, ?, ?)`. An empty list becomes `(NULL)`, which matches nothing
            if($value === []){
                $out .= "(NULL)";
                continue;
            }
            $out .= "(" . implode(", ", array_fill(0, count($value), "?")) . ")";
            foreach($value as $item){
                $bound[] = self::toScalar($item);
            }
        }
        return [$out, $bound];
    }

    private static function toScalar(int|float|string|bool|null $value) : int|float|string|null{
        return is_bool($value) ? (int) $value : $value;
    }
}
