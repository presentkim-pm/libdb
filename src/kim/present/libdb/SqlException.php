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

namespace kim\present\libdb;

/**
 * Thrown into the awaiting generator when a query fails on the database.
 *
 * Catch {@link DatabaseException} to handle every failure of libdb, or this class for the ones of a single statement.
 *
 * Besides the message it carries the driver error code and two classifications that callers use to decide what to do:
 * - {@link isTransient()}: the same work can succeed if it is run again later (lock timeouts, deadlocks, a dropped
 *   connection that was never used by the statement, a worker that is not running).
 * - {@link isOutcomeUnknown()}: the statement may or may not have been applied (for example the connection was lost
 *   while waiting for the answer). It must not be re-run blindly. It is never transient.
 */
final class SqlException extends DatabaseException{
    /** The most characters of the SQL that the message of the exception shows. */
    private const int EXCERPT_LENGTH = 120;
    /** SQLite result codes for "database is locked" and "table is locked". */
    private const array SQLITE_TRANSIENT = [5, 6];
    /**
     * MySQL error numbers: too many connections (1040), lock wait timeout (1205), deadlock (1213), server shutdown in
     * progress (1053), statement cancelled by max_execution_time (3024), disconnected for inactivity (4031), server
     * gone away (2006), lost connection (2013, see isOutcomeUnknown()), cannot connect (2002 socket, 2003 TCP).
     */
    private const array MYSQL_TRANSIENT = [1040, 1053, 1205, 1213, 2002, 2003, 2006, 2013, 3024, 4031];

    /**
     * Only libdb's drivers and workers create this exception: application code catches and reads it.
     *
     * @internal
     *
     * @param int|string|null $errorCode the driver error number or SQLSTATE, null when the failure has none
     */
    public function __construct(
        private readonly string $driverMessage,
        private readonly string $sql = "",
        ?\Throwable $previous = null,
        private readonly int|string|null $errorCode = null,
        private readonly bool $transient = false,
        private readonly bool $outcomeUnknown = false
    ){
        parent::__construct(
            $driverMessage . ($sql === "" ? "" : " [SQL: " . self::excerpt($sql) . "]"),
            $previous
        );
    }

    /**
     * Returns the message of the driver alone, without the SQL excerpt that {@link getMessage()} adds.
     */
    public function getDriverMessage() : string{
        return $this->driverMessage;
    }

    /** Shortens an SQL statement to one line of at most 120 characters. */
    private static function excerpt(string $sql) : string{
        $line = trim(preg_replace("/\s+/", " ", $sql) ?? $sql);
        return mb_strlen($line) > self::EXCERPT_LENGTH ? mb_substr($line, 0, self::EXCERPT_LENGTH - 3) . "..." : $line;
    }

    /** Returns the SQL that failed, or an empty string if the failure was not caused by a query. */
    public function getSql() : string{
        return $this->sql;
    }

    /** Returns the driver error code (SQLite result code or MySQL error number), or null if there is none. */
    public function getErrorCode() : int|string|null{
        return $this->errorCode;
    }

    /** Whether running the same work again later can succeed. Constraint violations and syntax errors are not. */
    public function isTransient() : bool{
        return $this->transient && !$this->outcomeUnknown;
    }

    /** Whether the statement may have been applied although it reported a failure. Do not re-run it blindly. */
    public function isOutcomeUnknown() : bool{
        return $this->outcomeUnknown;
    }

    /**
     * Whether the statement violated a UNIQUE constraint or a primary key (SQLite 2067 and 1555, or 19 with a unique
     * or primary key message; MySQL 1062 "duplicate entry"). Use it to tell "name already taken" from real failures.
     */
    public function isUniqueViolation() : bool{
        if($this->errorCode === 2067 || $this->errorCode === 1555 || $this->errorCode === 1062){
            return true;
        }
        return $this->errorCode === 19 && preg_match("/UNIQUE constraint failed|PRIMARY KEY/i", $this->getMessage()) === 1;
    }

    /**
     * Builds the exception of a failed SQLite statement from its result code. For libdb's drivers, not for callers.
     *
     * @internal
     */
    public static function fromSqlite(string $message, string $sql, int $code, ?\Throwable $previous = null) : self{
        return new self($message, $sql, $previous, $code, in_array($code & 0xFF, self::SQLITE_TRANSIENT, true));
    }

    /**
     * Builds the exception of a failed MySQL statement from its error number. For libdb's drivers, not for callers.
     *
     * @internal
     *
     * @param bool $outcomeUnknown the statement may have reached the server before the connection failed
     */
    public static function fromMysql(
        string $message,
        string $sql,
        int $code,
        ?\Throwable $previous = null,
        bool $outcomeUnknown = false
    ) : self{
        return new self(
            $message,
            $sql,
            $previous,
            $code,
            in_array($code, self::MYSQL_TRANSIENT, true),
            $outcomeUnknown
        );
    }

    /**
     * Builds the exception of a worker that is gone or cannot take the job. Nothing was run, so it is transient. For
     * libdb's workers, not for callers.
     *
     * @internal
     */
    public static function workerUnavailable(string $message, string $sql = "") : self{
        return new self($message, $sql, null, "worker", true);
    }
}
