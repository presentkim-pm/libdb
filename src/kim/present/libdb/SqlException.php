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
 * Besides the message it carries the driver error code and two classifications that callers use to decide what to do:
 * - {@link isTransient()}: the same work can succeed if it is run again later (lock timeouts, deadlocks, a dropped
 *   connection that was never used by the statement, a worker that is not running).
 * - {@link isOutcomeUnknown()}: the statement may or may not have been applied (for example the connection was lost
 *   while waiting for the answer). It must not be re-run blindly. It is never transient.
 */
final class SqlException extends \RuntimeException{
    /** SQLite result codes for "database is locked" and "table is locked". */
    private const array SQLITE_TRANSIENT = [5, 6];
    /** MySQL error numbers: lock wait timeout, deadlock, server gone away, lost connection (see isOutcomeUnknown()), cannot connect. */
    private const array MYSQL_TRANSIENT = [1205, 1213, 2006, 2013, 2002];

    /**
     * @param int|string|null $errorCode the driver error number or SQLSTATE, null when the failure has none
     */
    public function __construct(
        string $message,
        private readonly string $sql = "",
        ?\Throwable $previous = null,
        private readonly int|string|null $errorCode = null,
        private readonly bool $transient = false,
        private readonly bool $outcomeUnknown = false
    ){
        parent::__construct($message, 0, $previous);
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

    /** Builds the exception of a failed SQLite statement from its result code. */
    public static function fromSqlite(string $message, string $sql, int $code, ?\Throwable $previous = null) : self{
        return new self($message, $sql, $previous, $code, in_array($code & 0xFF, self::SQLITE_TRANSIENT, true));
    }

    /**
     * Builds the exception of a failed MySQL statement from its error number.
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

    /** Builds the exception of a worker that is gone or cannot take the job. Nothing was run, so it is transient. */
    public static function workerUnavailable(string $message, string $sql = "") : self{
        return new self($message, $sql, null, "worker", true);
    }
}
