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

namespace kim\present\libdb\driver;

use kim\present\libdb\CompiledQuery;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;
use SQLite3;
use SQLite3Stmt;

/**
 * Driver for SQLite files and in-memory databases.
 *
 * @internal
 */
final class SqliteDriver implements Driver{
    private SQLite3 $db;
    /** @var StatementCache<SQLite3Stmt> */
    private StatementCache $cache;

    /**
     * @throws SqlException if the database cannot be opened
     */
    public function __construct(string $file){
        $this->cache = new StatementCache(static function(SQLite3Stmt $statement) : void{
            $statement->close();
        });
        try{
            $this->db = new SQLite3($file);
            $this->db->enableExceptions(true);
            $this->db->busyTimeout(5000);
            $this->db->exec("PRAGMA foreign_keys = ON");
            $this->db->exec("PRAGMA temp_store = MEMORY");
            $this->db->exec("PRAGMA cache_size = -16000");
            if($file !== ":memory:"){
                $this->db->exec("PRAGMA journal_mode = WAL");
                //with WAL, NORMAL only risks the last commits on a power loss, never the integrity of the file
                $this->db->exec("PRAGMA synchronous = NORMAL");
            }
        }catch(\Throwable $e){
            throw new SqlException("Failed to open SQLite database \"$file\": " . $e->getMessage(), "", $e);
        }
    }

    public function execute(CompiledQuery $query) : QueryResult{
        $statement = null;
        $cacheable = StatementCache::isCacheable($query->sql);
        try{
            $statement = $cacheable ? $this->cache->get($query->sql) : null;
            if($statement === null){
                $statement = $this->db->prepare($query->sql);
                if($statement === false){
                    throw new \RuntimeException($this->db->lastErrorMsg());
                }
                if($cacheable){
                    $this->cache->put($query->sql, $statement);
                }
            }
            foreach($query->params as $index => $value){
                $statement->bindValue($index + 1, $value, self::typeOf($value));
            }
            $result = $statement->execute();
            if($result === false){
                throw new \RuntimeException($this->db->lastErrorMsg());
            }
            try{
                return $this->read($query->mode, $result);
            }finally{
                $result->finalize();
            }
        }catch(\Throwable $e){
            throw SqlException::fromSqlite($e->getMessage(), $query->sql, $this->errorCodeOf($e), $e);
        }finally{
            if($statement instanceof SQLite3Stmt){
                if($cacheable){
                    //release the locks and the bound values, the statement is reused by the next run of this SQL
                    //reset() reports the error of the failed run again, which is already being thrown
                    try{
                        $statement->reset();
                        $statement->clear();
                    }catch(\Throwable){
                    }
                }else{
                    $statement->close();
                }
            }
        }
    }

    public function executeBatch(array $queries, bool $wrap) : array{
        return BatchRunner::run($this, $queries, $wrap, "BEGIN IMMEDIATE");
    }

    public function close() : void{
        $this->cache->clear();
        $this->db->close();
    }

    private function read(QueryMode $mode, \SQLite3Result $result) : QueryResult{
        switch($mode){
            case QueryMode::SELECT:
                $rows = [];
                while(($row = $result->fetchArray(SQLITE3_ASSOC)) !== false){
                    $rows[] = ValueNormalizer::normalizeRow($row);
                }
                return new QueryResult($rows);
            case QueryMode::CHANGE:
                return new QueryResult([], $this->db->changes());
            case QueryMode::INSERT:
                $changes = $this->db->changes();
                return new QueryResult([], $changes, $changes > 0 ? $this->db->lastInsertRowID() : 0);
            default:
                //SQLite3Stmt::execute() already ran the statement to completion
                return new QueryResult();
        }
    }

    private function errorCodeOf(\Throwable $e) : int{
        $code = (int) $e->getCode();
        return $code !== 0 ? $code : $this->db->lastErrorCode();
    }

    private static function typeOf(int|float|string|null $value) : int{
        return match(true){
            $value === null => SQLITE3_NULL,
            is_int($value) => SQLITE3_INTEGER,
            is_float($value) => SQLITE3_FLOAT,
            //binary strings keep their exact bytes only as BLOB
            mb_check_encoding($value, "UTF-8") => SQLITE3_TEXT,
            default => SQLITE3_BLOB
        };
    }
}
