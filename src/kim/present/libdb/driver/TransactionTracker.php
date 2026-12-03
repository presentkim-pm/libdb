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

use kim\present\libdb\SqlException;

/**
 * Follows the transaction of one connection from the statements that were sent, and what a lost connection means for
 * it. A transaction cannot survive a lost connection: the server rolled it back. The next statements must not run on
 * the new connection as if nothing had happened, because they would be committed one by one outside of any
 * transaction. So the transaction is poisoned: every statement fails until it is ended with ROLLBACK (or a new BEGIN).
 * A deadlock (MySQL 1213) is the same: InnoDB rolls back the whole transaction, not just the failing statement.
 *
 * @internal
 */
final class TransactionTracker{
    /** MySQL error number of a deadlock, which rolls back the whole transaction. */
    private const int DEADLOCK = 1213;

    private bool $open = false;
    private bool $lost = false;
    /** @var int the error code of the failure that poisoned the transaction */
    private int $lostCode = 2006;
    private string $lostReason = "the connection to the database was lost: the server rolled it back";

    /** Whether a transaction is open on the connection. */
    public function isOpen() : bool{
        return $this->open;
    }

    /** Whether a transaction was lost with its connection and has not been ended by ROLLBACK yet. */
    public function isPoisoned() : bool{
        return $this->lost;
    }

    /**
     * Checks a statement before it is sent.
     *
     * @return bool true if the statement was handled here and must not be sent: a ROLLBACK of a poisoned transaction
     *              only ends the poison, as the server has rolled back already
     * @throws SqlException if the transaction is poisoned and the statement is not a ROLLBACK or a new BEGIN
     */
    public function beforeStatement(string $sql) : bool{
        if(!$this->lost){
            return false;
        }
        $head = self::head($sql);
        if(self::isRollback($head)){
            $this->lost = false;
            $this->open = false;
            return true;
        }
        if(self::isBegin($head)){
            $this->lost = false;
            return false;
        }
        throw new SqlException(
            "The transaction was aborted because " . $this->lostReason . ", "
            . (self::isCommit($head) ? "so it cannot be committed" : "so this statement was not run"),
            $sql,
            null,
            $this->lostCode,
            $this->lostCode === self::DEADLOCK
        );
    }

    /**
     * Notes that the connection was lost.
     *
     * @return bool whether a transaction was open, and is now poisoned
     */
    public function connectionLost() : bool{
        $wasOpen = $this->open;
        if($wasOpen){
            $this->lost = true;
            $this->lostCode = 2006;
            $this->lostReason = "the connection to the database was lost: the server rolled it back";
        }
        $this->open = false;
        return $wasOpen;
    }

    /**
     * Notes that a statement failed with the error number. A deadlock rolls back the whole transaction on the server,
     * so the transaction is poisoned like one that lost its connection.
     *
     * @return bool whether a transaction was open, and is now poisoned
     */
    public function statementFailed(int $code) : bool{
        if($code !== self::DEADLOCK || !$this->open){
            return false;
        }
        $this->open = false;
        $this->lost = true;
        $this->lostCode = $code;
        $this->lostReason = "the server rolled it back after a deadlock";
        return true;
    }

    /** Notes that a statement succeeded. */
    public function afterStatement(string $sql) : void{
        $head = self::head($sql);
        if(self::isBegin($head)){
            $this->open = true;
        }elseif(self::isCommit($head) || self::isRollback($head)){
            $this->open = false;
        }
    }

    /** Whether the statement is a COMMIT. */
    public static function isCommitStatement(string $sql) : bool{
        return str_starts_with(self::head($sql), "COMMIT");
    }

    private static function isCommit(string $head) : bool{
        return str_starts_with($head, "COMMIT");
    }

    private static function isBegin(string $head) : bool{
        return str_starts_with($head, "BEGIN") || str_starts_with($head, "START TRANSACTION");
    }

    private static function isRollback(string $head) : bool{
        return str_starts_with($head, "ROLLBACK") && !str_starts_with($head, "ROLLBACK TO");
    }

    private static function head(string $sql) : string{
        return strtoupper(substr(ltrim($sql), 0, 20));
    }
}
