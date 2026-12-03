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

namespace kim\present\libdb\tests;

use kim\present\libdb\driver\TransactionTracker;
use kim\present\libdb\SqlException;
use kim\present\libdb\thread\RestartBudget;
use PHPUnit\Framework\TestCase;

/** The bookkeeping that the MySQL driver and the thread executor do, without a server or a thread. */
final class ConnectionStateTest extends TestCase{
    public function testALostConnectionPoisonsTheTransactionUntilItIsRolledBack() : void{
        $tracker = new TransactionTracker();
        self::assertFalse($tracker->beforeStatement("BEGIN"));
        $tracker->afterStatement("BEGIN");
        self::assertTrue($tracker->isOpen());
        self::assertFalse($tracker->beforeStatement("UPDATE t SET a = 1"));

        // the connection dropped (2006) while the body ran: the server rolled the transaction back
        self::assertTrue($tracker->connectionLost());
        self::assertTrue($tracker->isPoisoned());
        self::assertFalse($tracker->isOpen());

        foreach(["UPDATE t SET a = 2", "SELECT 1", "INSERT INTO t VALUES (1)", "SAVEPOINT libdb_batch"] as $sql){
            try{
                $tracker->beforeStatement($sql);
                self::fail($sql . " must fail in a poisoned transaction");
            }catch(SqlException $e){
                self::assertStringContainsString("aborted", $e->getMessage());
                self::assertStringContainsString("not run", $e->getMessage());
            }
        }
        try{
            $tracker->beforeStatement("COMMIT");
            self::fail("COMMIT must fail in a poisoned transaction");
        }catch(SqlException $e){
            self::assertStringContainsString("cannot be committed", $e->getMessage());
        }

        // ROLLBACK ends the poison without a round trip, then the connection is usable again
        self::assertTrue($tracker->beforeStatement("ROLLBACK"));
        self::assertFalse($tracker->isPoisoned());
        self::assertFalse($tracker->beforeStatement("SELECT 1"));
    }

    public function testALostConnectionOutsideATransactionPoisonsNothing() : void{
        $tracker = new TransactionTracker();
        self::assertFalse($tracker->connectionLost());
        self::assertFalse($tracker->isPoisoned());
        self::assertFalse($tracker->beforeStatement("SELECT 1"));
    }

    public function testACommittedOrRolledBackTransactionIsNoLongerOpen() : void{
        $tracker = new TransactionTracker();
        $tracker->afterStatement("START TRANSACTION");
        self::assertTrue($tracker->isOpen());
        $tracker->afterStatement("ROLLBACK TO SAVEPOINT x");
        self::assertTrue($tracker->isOpen());
        $tracker->afterStatement("COMMIT");
        self::assertFalse($tracker->isOpen());
        self::assertTrue(TransactionTracker::isCommitStatement("  commit"));
    }

    public function testAWorkerThatStaysHealthyGetsItsRestartsBack() : void{
        $budget = new RestartBudget(3, 600.0);
        self::assertTrue($budget->tryRestart(0, 0.0));
        self::assertTrue($budget->tryRestart(0, 10.0));
        self::assertTrue($budget->tryRestart(0, 20.0));
        self::assertFalse($budget->tryRestart(0, 30.0), "dying all the time ends in giving the slot up");
        self::assertSame(3, $budget->used(0));
        self::assertTrue($budget->tryRestart(1, 30.0), "slots count separately");

        // a replacement that survived ten minutes starts a new count
        $budget = new RestartBudget(3, 600.0);
        $budget->tryRestart(0, 0.0);
        $budget->tryRestart(0, 10.0);
        $budget->tryRestart(0, 20.0);
        self::assertTrue($budget->tryRestart(0, 700.0));
        self::assertSame(1, $budget->used(0));
    }
}
