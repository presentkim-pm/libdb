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

use kim\present\libdb\QueryMode;

/**
 * The decisions of the MySQL driver about an idle connection and a lost connection, as pure functions so that they are
 * tested without a server.
 *
 * Error 2006 ("server has gone away") and 4031 ("disconnected for inactivity") are documented as "the connection was
 * already closed", but the driver only knows the number: a proxy or a failover can drop a connection after it took the
 * statement. So a statement is run again after them only when running it twice is harmless (a SELECT). Everything
 * else is reported as outcome unknown, like 2013. Writes after an idle period are protected by a probe instead: the
 * driver sends a cheap statement of its own first, so a dead connection is replaced before anything of the caller is
 * sent.
 *
 * @internal
 */
final class ConnectionLossPolicy{
    /** A connection that was not used for longer than this many seconds is probed with {@link PROBE_SQL} first. */
    public const int IDLE_PROBE_SECONDS = 10;
    /** The statement that probes a connection: it reads and changes nothing. */
    public const string PROBE_SQL = "DO 1";
    /** Error numbers of a connection that the server dropped: "server has gone away" and "lost connection". */
    public const array CONNECTION_LOST = [2006, 2013, 4031];
    /** "server has gone away", and "disconnected because of inactivity" (MySQL 8 `interactive_timeout`). */
    private const array NEVER_SENT = [2006, 4031];

    private function __construct(){
    }

    /**
     * Whether the connection must be probed before the next statement.
     *
     * @param int  $idleNanoseconds the time since the connection was last used
     * @param bool $inTransaction   a transaction cannot be moved to a new connection, so it is never probed: its
     *                              statement finds out that the connection is gone and the transaction is aborted
     */
    public static function needsProbe(int $idleNanoseconds, bool $inTransaction) : bool{
        return !$inTransaction && $idleNanoseconds > self::IDLE_PROBE_SECONDS * 1_000_000_000;
    }

    /** Whether the error number says that the connection is gone. */
    public static function isConnectionLost(int $code) : bool{
        return in_array($code, self::CONNECTION_LOST, true);
    }

    /**
     * The error number to act on. mysqlnd reports a read timeout as 2006 although the statement was sent: that is a
     * 2013 in disguise.
     */
    public static function effectiveCode(int $code, bool $readTimedOut) : int{
        return $readTimedOut ? 2013 : $code;
    }

    /**
     * Decides what happens to a statement that failed with a lost connection.
     *
     * @param int       $code             the error number, after {@link effectiveCode()}
     * @param QueryMode $mode             the kind of statement
     * @param bool      $wasInTransaction a transaction was open on the connection
     * @param bool      $alreadyRetried   the statement was run again once already
     * @param bool      $isCommit         the statement is a COMMIT
     */
    public static function decide(
        int $code,
        QueryMode $mode,
        bool $wasInTransaction,
        bool $alreadyRetried,
        bool $isCommit
    ) : LostConnectionAction{
        if(
            in_array($code, self::NEVER_SENT, true)
            && $mode === QueryMode::SELECT
            && !$wasInTransaction
            && !$alreadyRetried
        ){
            return LostConnectionAction::RERUN;
        }
        // a lost COMMIT may even have committed. A lost statement inside a transaction is not unknown: the server
        // rolled the transaction back
        if($isCommit || (!$wasInTransaction && $mode !== QueryMode::SELECT)){
            return LostConnectionAction::FAIL_UNKNOWN;
        }
        return LostConnectionAction::FAIL;
    }
}
