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

/**
 * Driver for MySQL and MariaDB servers, built on mysqli prepared statements.
 *
 * @internal
 */
final class MysqlDriver implements Driver{
    /** Error numbers of a connection that the server dropped: "server has gone away" and "lost connection". */
    private const array CONNECTION_LOST = [2006, 2013, 4031];
    /**
     * Error numbers that say the statement never reached the server, so it is safe to run it again on a new
     * connection: "server has gone away", and "disconnected because of inactivity" (MySQL 8 `interactive_timeout`).
     */
    private const array NEVER_SENT = [2006, 4031];

    private ?mysqli $mysqli = null;
    /** The transaction of the connection, tracked from the statements that were run. */
    private readonly TransactionTracker $transaction;
    /** @var StatementCache<mysqli_stmt> prepared statements of the current connection */
    private StatementCache $cache;

    /**
     * @throws SqlException if the connection cannot be established
     */
    public function __construct(private readonly DatabaseConfig $config){
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->transaction = new TransactionTracker();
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
        if($this->transaction->beforeStatement($query->sql)){
            // the ROLLBACK of a transaction that was lost with its connection: there is nothing left to roll back
            return new QueryResult();
        }
        $retried = false;
        while(true){
            $started = hrtime(true);
            try{
                return $this->executeOnce($this->connection(), $query);
            }catch(mysqli_sql_exception $e){
                $code = (int) $e->getCode();
                if(!in_array($code, self::CONNECTION_LOST, true)){
                    //a deadlock rolled back the whole transaction, not just this statement
                    $this->transaction->statementFailed($code);
                    throw SqlException::fromMysql($e->getMessage(), $query->sql, $code, $e);
                }
                //the server dropped us, so whatever transaction was open is gone and the next statement reconnects.
                //That transaction is poisoned: its next statements fail instead of running one by one on the new
                //connection outside of any transaction, and its COMMIT fails
                $wasInTransaction = $this->transaction->connectionLost();
                $this->mysqli = null;
                //statements belong to the dead connection
                $this->cache->clear();
                //2006 means the statement never reached the server, so running it again on a new connection is safe.
                //2013 means the connection broke while the server was working on it: the statement may have been
                //applied (a lost COMMIT may even have committed), so it is reported instead of being run again
                //mysqlnd also reports a read timeout as 2006, after the statement was sent: that is a 2013 in disguise
                $timedOut = $this->config->readTimeout > 0 && (hrtime(true) - $started) / 1e9 >= $this->config->readTimeout - 0.05;
                if($timedOut){
                    $code = 2013;
                }
                if(in_array($code, self::NEVER_SENT, true) && !$wasInTransaction && !$retried){
                    $retried = true;
                    continue;
                }
                $lostCommit = TransactionTracker::isCommitStatement($query->sql);
                $unknown = $code === 2013 && ($lostCommit || (!$wasInTransaction && $query->mode !== QueryMode::SELECT));
                throw SqlException::fromMysql(
                    $unknown ? "Outcome unknown, the connection was lost: " . $e->getMessage() : $e->getMessage(),
                    $query->sql,
                    $code,
                    $e,
                    $unknown
                );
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
            $mysqli = new mysqli();
            $mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, $this->config->connectTimeout);
            $mysqli->options(MYSQLI_OPT_READ_TIMEOUT, $this->config->readTimeout);
            $flags = 0;
            $ssl = $this->config->ssl;
            if($ssl !== null){
                $mysqli->ssl_set(
                    $ssl->key === "" ? null : $ssl->key,
                    $ssl->cert === "" ? null : $ssl->cert,
                    $ssl->ca === "" ? null : $ssl->ca,
                    null,
                    null
                );
                $flags = MYSQLI_CLIENT_SSL | ($ssl->verify
                    ? MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT
                    : MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT);
            }
            $socket = $this->config->socket;
            $mysqli->real_connect(
                $socket === "" ? $this->config->host : "localhost",
                $this->config->username,
                $this->config->password,
                $this->config->schema,
                $this->config->port,
                $socket === "" ? null : $socket,
                $flags
            );
            $mysqli->set_charset("utf8mb4");
            foreach($this->config->initCommands as $command){
                $mysqli->query($command);
            }
        }catch(\Throwable $e){
            //the exception is not chained: its stack trace holds the connection arguments, including the password
            throw SqlException::fromMysql("Failed to connect to MySQL: " . $e->getMessage(), "", (int) $e->getCode());
        }
        $this->cache->clear();
        $this->mysqli = $mysqli;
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
            $this->transaction->afterStatement($query->sql);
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
        $this->transaction->afterStatement($query->sql);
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
}
