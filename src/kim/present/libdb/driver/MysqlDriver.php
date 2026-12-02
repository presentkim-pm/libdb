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
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;

/** Driver for MySQL and MariaDB servers, built on mysqli prepared statements. */
final class MysqlDriver implements Driver{
    /** Error numbers of a connection that the server dropped: "server has gone away" and "lost connection". */
    private const array CONNECTION_LOST = [2006, 2013];

    private ?mysqli $mysqli = null;
    /** Whether a transaction is open on the current connection, tracked from the statements that were run. */
    private bool $inTransaction = false;
    /** @var StatementCache<mysqli_stmt> prepared statements of the current connection */
    private StatementCache $cache;

    /**
     * @throws SqlException if the connection cannot be established
     */
    public function __construct(private readonly DatabaseConfig $config){
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->cache = new StatementCache(static function(mysqli_stmt $statement) : void{
            try{
                $statement->close();
            }catch(mysqli_sql_exception){
                //the connection is already gone
            }
        });
        $this->connect();
    }

    public function execute(CompiledQuery $query) : QueryResult{
        $retried = false;
        while(true){
            try{
                return $this->executeOnce($this->connection(), $query);
            }catch(mysqli_sql_exception $e){
                if(!in_array($e->getCode(), self::CONNECTION_LOST, true)){
                    throw new SqlException($e->getMessage(), $query->sql, $e);
                }
                //the server dropped us, so whatever transaction was open is gone and the next statement reconnects
                $wasInTransaction = $this->inTransaction;
                $this->inTransaction = false;
                $this->mysqli = null;
                //statements belong to the dead connection
                $this->cache->clear();
                if($wasInTransaction || $retried){
                    throw new SqlException($e->getMessage(), $query->sql, $e);
                }
                $retried = true;
            }
        }
    }

    public function executeBatch(array $queries, bool $wrap) : array{
        return BatchRunner::run($this, $queries, $wrap, "BEGIN");
    }

    public function close() : void{
        $this->cache->clear();
        if($this->mysqli !== null){
            try{
                $this->mysqli->close();
            }catch(mysqli_sql_exception){
                //the connection is already gone
            }
            $this->mysqli = null;
        }
    }

    /**
     * @throws SqlException
     */
    private function connection() : mysqli{
        if($this->mysqli === null){
            $this->connect();
        }
        return $this->mysqli ?? throw new SqlException("MySQL connection is not available");
    }

    /**
     * @throws SqlException
     */
    private function connect() : void{
        try{
            $mysqli = new mysqli(
                $this->config->host,
                $this->config->username,
                $this->config->password,
                $this->config->schema,
                $this->config->port
            );
            $mysqli->set_charset("utf8mb4");
        }catch(\Throwable $e){
            throw new SqlException("Failed to connect to MySQL: " . $e->getMessage(), "", $e);
        }
        $this->cache->clear();
        $this->mysqli = $mysqli;
        $this->inTransaction = false;
    }

    /**
     * @throws mysqli_sql_exception
     */
    private function executeOnce(mysqli $mysqli, CompiledQuery $query) : QueryResult{
        if($query->mode === QueryMode::GENERIC && count($query->params) === 0){
            $result = $mysqli->query($query->sql);
            if($result instanceof mysqli_result){
                $result->free();
            }
            $this->trackTransaction($query->sql);
            return new QueryResult();
        }

        $cacheable = StatementCache::isCacheable($query->sql);
        $statement = $cacheable ? $this->cache->get($query->sql) : null;
        if($statement === null){
            $statement = $mysqli->prepare($query->sql);
            if($statement === false){
                throw new SqlException($mysqli->error, $query->sql);
            }
            if($cacheable){
                $this->cache->put($query->sql, $statement);
            }
        }
        try{
            if(count($query->params) > 0){
                $params = $query->params;
                $statement->bind_param(self::typesOf($params), ...$params);
            }
            $statement->execute();
            $queryResult = match($query->mode){
                QueryMode::SELECT => new QueryResult($this->fetchRows($statement->get_result())),
                QueryMode::CHANGE => new QueryResult([], (int) $statement->affected_rows),
                QueryMode::INSERT => new QueryResult(
                    [],
                    (int) $statement->affected_rows,
                    (int) $statement->affected_rows > 0 ? (int) $statement->insert_id : 0
                ),
                QueryMode::GENERIC => new QueryResult()
            };
        }finally{
            if($cacheable){
                try{
                    $statement->reset();
                }catch(mysqli_sql_exception){
                    //a lost connection is reported by the statement that failed
                }
            }else{
                $statement->close();
            }
        }
        $this->trackTransaction($query->sql);
        return $queryResult;
    }

    /**
     * @return list<array<string, int|float|string|null>>
     */
    private function fetchRows(mysqli_result|false $result) : array{
        if($result === false){
            return [];
        }
        $rows = [];
        foreach($result->fetch_all(MYSQLI_ASSOC) as $row){
            $rows[] = ValueNormalizer::normalizeRow($row);
        }
        $result->free();
        return $rows;
    }

    /** @param list<int|float|string|null> $params */
    private static function typesOf(array $params) : string{
        $types = "";
        foreach($params as $param){
            $types .= match(true){
                is_int($param) => "i",
                is_float($param) => "d",
                default => "s"
            };
        }
        return $types;
    }

    private function trackTransaction(string $sql) : void{
        $head = strtoupper(substr(ltrim($sql), 0, 20));
        if(str_starts_with($head, "BEGIN") || str_starts_with($head, "START TRANSACTION")){
            $this->inTransaction = true;
        }elseif(
            str_starts_with($head, "COMMIT") ||
            (str_starts_with($head, "ROLLBACK") && !str_starts_with($head, "ROLLBACK TO"))
        ){
            $this->inTransaction = false;
        }
    }
}
