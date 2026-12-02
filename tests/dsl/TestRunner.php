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

namespace kim\present\libdb\tests\dsl;

use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\query\QueryBuilderTrait;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SqlException;
use SQLite3;

/** A query runner for tests: runs on an in-memory SQLite database, or only compiles when it has none. */
final class TestRunner implements QueryRunner{
    use QueryBuilderTrait;

    public function __construct(
        private readonly Dialect $dialect,
        private readonly ?SQLite3 $sqlite = null
    ){
        $this->sqlite?->enableExceptions(true);
        $this->sqlite?->exec("PRAGMA foreign_keys = ON");
    }

    public function getDialect() : Dialect{
        return $this->dialect;
    }

    public function runBatch(array $queries) : Generator{
        $results = [];
        foreach($queries as $query){
            $results[] = yield from $this->run($query);
        }
        return $results;
    }

    public function run(CompiledQuery $query) : Generator{
        yield from [];
        $sqlite = $this->sqlite ?? throw new \LogicException("This runner cannot execute queries");
        try{
            $statement = $sqlite->prepare($query->sql);
            if($statement === false){
                throw new SqlException($sqlite->lastErrorMsg(), $query->sql);
            }
            foreach($query->params as $index => $param){
                $statement->bindValue($index + 1, $param, match(true){
                    $param === null => SQLITE3_NULL,
                    is_int($param) => SQLITE3_INTEGER,
                    is_float($param) => SQLITE3_FLOAT,
                    default => SQLITE3_TEXT
                });
            }
            $result = $statement->execute();
            if($result === false){
                throw new SqlException($sqlite->lastErrorMsg(), $query->sql);
            }
            $rows = [];
            if($query->mode === QueryMode::SELECT){
                while(($row = $result->fetchArray(SQLITE3_ASSOC)) !== false){
                    $clean = [];
                    foreach($row as $key => $value){
                        $clean[$key] = match(true){
                            $value === null, is_int($value), is_float($value), is_string($value) => $value,
                            default => throw new \UnexpectedValueException("Unexpected value of type " . get_debug_type($value))
                        };
                    }
                    $rows[] = $clean;
                }
            }
            $result->finalize();
            return new QueryResult(
                $rows,
                $sqlite->changes(),
                $query->mode === QueryMode::INSERT ? $sqlite->lastInsertRowID() : null
            );
        }catch(\Exception $e){
            throw $e instanceof SqlException ? $e : new SqlException($e->getMessage(), $query->sql, $e);
        }
    }
}
