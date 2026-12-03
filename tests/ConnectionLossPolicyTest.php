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

use kim\present\libdb\driver\ConnectionLossPolicy;
use kim\present\libdb\driver\LostConnectionAction;
use kim\present\libdb\QueryMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the MySQL driver does with an idle or a lost connection, decided without a server. */
final class ConnectionLossPolicyTest extends TestCase{
    private const int SECOND = 1_000_000_000;

    public function testOnlyAnIdleConnectionOutsideATransactionIsProbed() : void{
        self::assertFalse(ConnectionLossPolicy::needsProbe(0, false));
        self::assertFalse(ConnectionLossPolicy::needsProbe(10 * self::SECOND, false));
        self::assertTrue(ConnectionLossPolicy::needsProbe(10 * self::SECOND + 1, false));
        self::assertFalse(ConnectionLossPolicy::needsProbe(3600 * self::SECOND, true));
    }

    public function testConnectionLostCodes() : void{
        foreach([2006, 2013, 4031] as $code){
            self::assertTrue(ConnectionLossPolicy::isConnectionLost($code));
        }
        foreach([1205, 1213, 1062, 2002, 2003, 0] as $code){
            self::assertFalse(ConnectionLossPolicy::isConnectionLost($code));
        }
    }

    public function testAReadTimeoutIsAlwaysA2013() : void{
        self::assertSame(2013, ConnectionLossPolicy::effectiveCode(2006, true));
        self::assertSame(2013, ConnectionLossPolicy::effectiveCode(2013, true));
        self::assertSame(2006, ConnectionLossPolicy::effectiveCode(2006, false));
        self::assertSame(4031, ConnectionLossPolicy::effectiveCode(4031, false));
    }

    #[DataProvider("decisions")]
    public function testDecision(
        LostConnectionAction $expected,
        int $code,
        QueryMode $mode,
        bool $inTransaction,
        bool $retried,
        bool $commit
    ) : void{
        self::assertSame($expected, ConnectionLossPolicy::decide($code, $mode, $inTransaction, $retried, $commit));
    }

    /** @return iterable<string, array{LostConnectionAction, int, QueryMode, bool, bool, bool}> */
    public static function decisions() : iterable{
        $rerun = LostConnectionAction::RERUN;
        $unknown = LostConnectionAction::FAIL_UNKNOWN;
        $fail = LostConnectionAction::FAIL;
        // a SELECT outside a transaction is run again once, after 2006 and 4031
        yield "SELECT 2006" => [$rerun, 2006, QueryMode::SELECT, false, false, false];
        yield "SELECT 4031" => [$rerun, 4031, QueryMode::SELECT, false, false, false];
        yield "SELECT 2006 again" => [$fail, 2006, QueryMode::SELECT, false, true, false];
        // 2013 is never run again, and a lost SELECT does not change anything
        yield "SELECT 2013" => [$fail, 2013, QueryMode::SELECT, false, false, false];
        // a write is never run again, whatever the code: the number does not prove that it was not sent
        yield "INSERT 2006" => [$unknown, 2006, QueryMode::INSERT, false, false, false];
        yield "INSERT 4031" => [$unknown, 4031, QueryMode::INSERT, false, false, false];
        yield "INSERT 2013" => [$unknown, 2013, QueryMode::INSERT, false, false, false];
        yield "CHANGE 2006" => [$unknown, 2006, QueryMode::CHANGE, false, false, false];
        yield "GENERIC 2006" => [$unknown, 2006, QueryMode::GENERIC, false, false, false];
        // inside a transaction the server rolled it back: nothing is unknown, except a lost COMMIT
        yield "in transaction SELECT 2006" => [$fail, 2006, QueryMode::SELECT, true, false, false];
        yield "in transaction CHANGE 2006" => [$fail, 2006, QueryMode::CHANGE, true, false, false];
        yield "in transaction CHANGE 2013" => [$fail, 2013, QueryMode::CHANGE, true, false, false];
        yield "COMMIT 2006" => [$unknown, 2006, QueryMode::GENERIC, true, false, true];
        yield "COMMIT 2013" => [$unknown, 2013, QueryMode::GENERIC, true, false, true];
    }
}
