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
    private ?mysqli $mysqli = null;
    /** @var int hrtime(true) of the last time that the connection was used successfully or opened */
    private int $lastUsed = 0;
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
                $this->probeIfIdle();
                return $this->executeOnce($this->connection(), $query);
            }catch(mysqli_sql_exception $e){
                $code = (int) $e->getCode();
                if(!ConnectionLossPolicy::isConnectionLost($code)){
                    //a deadlock rolled back the whole transaction, not just this statement
                    $this->transaction->statementFailed($code);
                    throw SqlException::fromMysql($e->getMessage(), $query->sql, $code, $e);
                }
                //the server dropped us, so whatever transaction was open is gone and the next statement reconnects.
                //That transaction is poisoned: its next statements fail instead of running one by one on the new
                //connection outside of any transaction, and its COMMIT fails
                $wasInTransaction = $this->transaction->connectionLost();
                $this->discardConnection();
                //mysqlnd also reports a read timeout as 2006, after the statement was sent: that is a 2013 in disguise
                $timedOut = $this->config->readTimeout > 0 && (hrtime(true) - $started) / 1e9 >= $this->config->readTimeout - 0.05;
                $code = ConnectionLossPolicy::effectiveCode($code, $timedOut);
                //the number alone does not prove that the statement was never sent (a proxy or a failover can drop a
                //connection after it took the statement), so only a SELECT is run again. A write is reported as
                //outcome unknown. The idle probe makes this rare: a dead idle connection is replaced before the
                //statement of the caller is sent
                $action = ConnectionLossPolicy::decide(
                    $code,
                    $query->mode,
                    $wasInTransaction,
                    $retried,
                    TransactionTracker::isCommitStatement($query->sql)
                );
                if($action === LostConnectionAction::RERUN){
                    $retried = true;
                    continue;
                }
                $unknown = $action === LostConnectionAction::FAIL_UNKNOWN;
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

    /**
     * Sends a cheap statement of the driver's own when the connection has been idle for a while, so that a connection
     * that the server dropped is replaced before the statement of the caller is sent: nothing of the caller's was
     * sent, so nothing can be applied twice. Not inside a transaction.
     */
    private function probeIfIdle() : void{
        $mysqli = $this->mysqli;
        if($mysqli === null){
            return;
        }
        $idle = hrtime(true) - $this->lastUsed;
        if(!ConnectionLossPolicy::needsProbe($idle, $this->transaction->isOpen())){
            return;
        }
        try{
            $mysqli->query(ConnectionLossPolicy::PROBE_SQL);
            $this->lastUsed = hrtime(true);
        }catch(mysqli_sql_exception $e){
            if(ConnectionLossPolicy::isConnectionLost((int) $e->getCode())){
                //the next call of connection() opens a new connection
                $this->discardConnection();
            }
            //any other error is left to the statement of the caller
        }
    }

    private function discardConnection() : void{
        $this->mysqli = null;
        //statements belong to the dead connection
        $this->cache->clear();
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
                if($ssl->ca !== "" && !is_file($ssl->ca)){
                    throw new SqlException("mysql.ssl.ca is not a readable file: " . $ssl->ca);
                }
                [$caFile, $caDir] = $ssl->trustAnchors();
                $mysqli->ssl_set(
                    $ssl->key === "" ? null : $ssl->key,
                    $ssl->cert === "" ? null : $ssl->cert,
                    $caFile,
                    $caDir,
                    null
                );
                //verification is asked for in both ways: the option, and the flag of the connection
                $mysqli->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, $ssl->verify ? 1 : 0);
                $flags = MYSQLI_CLIENT_SSL | ($ssl->verify
                    ? MYSQLI_CLIENT_SSL_VERIFY_SERVER_CERT
                    : MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT);
            }
            $socket = $this->config->socket;
            //a failed TLS handshake is only reported as a warning with the reason ("certificate verify failed"), next
            //to a generic exception: keep the reason for the message, and keep the warning out of the server log
            $warning = null;
            set_error_handler(static function(int $severity, string $message) use (&$warning) : bool{
                $warning ??= $message;
                return true;
            });
            try{
                $mysqli->real_connect(
                    $socket === "" ? $this->config->host : "localhost",
                    $this->config->username,
                    $this->config->password,
                    $this->config->schema,
                    $this->config->port,
                    $socket === "" ? null : $socket,
                    $flags
                );
            }catch(mysqli_sql_exception $e){
                throw $warning === null ? $e : new mysqli_sql_exception($e->getMessage() . " (" . $warning . ")", $e->getCode());
            }finally{
                restore_error_handler();
            }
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
        $this->lastUsed = hrtime(true);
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
            $this->lastUsed = hrtime(true);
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
        $this->lastUsed = hrtime(true);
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
