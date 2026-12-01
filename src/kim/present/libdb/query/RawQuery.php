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
 */
final class RawQuery{
    private readonly string $sql;
    /** @var list<int|float|string|null> */
    private readonly array $params;

    /**
     * @param array<int|string, int|float|string|bool|null> $params a list for `?` placeholders, a map for `:name`
     *
     * @throws InvalidArgumentException if placeholders and parameters do not match, or both styles are mixed
     */
    public function __construct(private readonly QueryRunner $runner, string $sql, array $params = []){
        [$this->sql, $this->params] = self::bind(
            $sql,
            $params,
            $runner->getDialect()->getType() === DialectType::MYSQL
        );
    }

    /**
     * Creates the query from SQL that may differ per dialect.
     *
     * @param string|array<string, string>                  $sql    one SQL for every dialect, or a map keyed by
     *                                                              dialect name (`sqlite`, `mysql`)
     * @param array<int|string, int|float|string|bool|null> $params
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
     * @throws \kim\present\libdb\SqlException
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
     * @throws \kim\present\libdb\SqlException
     */
    public function fetchOne() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::SELECT));
        return $result->rows[0] ?? null;
    }

    /**
     * Runs an UPDATE, DELETE or similar statement and returns the number of affected rows.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws \kim\present\libdb\SqlException
     */
    public function execute() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::CHANGE));
        return $result->affectedRows;
    }

    /**
     * Runs an INSERT statement and returns the generated id (0 if no row was inserted).
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws \kim\present\libdb\SqlException
     */
    public function insert() : Generator{
        $result = yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::INSERT));
        return $result->insertId ?? 0;
    }

    /**
     * Runs a statement whose result does not matter, such as DDL.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws \kim\present\libdb\SqlException
     */
    public function run() : Generator{
        yield from $this->runner->run(new CompiledQuery($this->sql, $this->params, QueryMode::GENERIC));
    }

    /**
     * @param array<int|string, int|float|string|bool|null> $params
     *
     * @return array{string, list<int|float|string|null>}
     */
    private static function bind(string $sql, array $params, bool $backslashEscapes) : array{
        $length = strlen($sql);
        $out = "";
        /** @var list<string> $names named placeholders in order of appearance */
        $names = [];
        $positional = 0;
        $i = 0;
        while($i < $length){
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? "";
            if($char === "'" || $char === '"' || $char === "`"){
                $end = self::findQuoteEnd($sql, $i, $backslashEscapes && $char !== "`");
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
            }elseif($char === "-" && $next === "-"){
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $length : $end;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
            }elseif($char === "/" && $next === "*"){
                $end = strpos($sql, "*/", $i + 2);
                $end = $end === false ? $length : $end + 2;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
            }elseif($char === ":" && $next === ":"){
                $out .= "::";
                $i += 2;
            }elseif($char === ":" && preg_match('/\G[A-Za-z0-9_]+/', $sql, $match, 0, $i + 1) === 1){
                $names[] = $match[0];
                $out .= "?";
                $i += 1 + strlen($match[0]);
            }else{
                if($char === "?"){
                    ++$positional;
                }
                $out .= $char;
                ++$i;
            }
        }

        if(count($names) > 0 && $positional > 0){
            throw new InvalidArgumentException("Named (:name) and positional (?) parameters cannot be mixed");
        }

        $bound = [];
        if(count($names) > 0){
            foreach($names as $name){
                $value = array_key_exists($name, $params) ? $params[$name] : (
                    array_key_exists(":$name", $params) ? $params[":$name"] : throw new InvalidArgumentException(
                        "Missing value for parameter :$name"
                    )
                );
                $bound[] = self::toScalar($value);
            }
        }else{
            if(count($params) !== $positional || !array_is_list($params)){
                throw new InvalidArgumentException(
                    "Expected a list of $positional values for the ? placeholders, got " . count($params)
                );
            }
            foreach($params as $value){
                $bound[] = self::toScalar($value);
            }
        }
        return [$out, $bound];
    }

    /** Returns the offset just after the quote that closes the one opened at $start. */
    private static function findQuoteEnd(string $sql, int $start, bool $backslashEscapes) : int{
        $quote = $sql[$start];
        $length = strlen($sql);
        for($i = $start + 1; $i < $length; ++$i){
            if($backslashEscapes && $sql[$i] === "\\"){
                ++$i;
            }elseif($sql[$i] === $quote){
                //a doubled quote is an escaped quote, which the next round treats as a new string right away
                return $i + 1;
            }
        }
        return $length;
    }

    private static function toScalar(int|float|string|bool|null $value) : int|float|string|null{
        return is_bool($value) ? (int) $value : $value;
    }
}
