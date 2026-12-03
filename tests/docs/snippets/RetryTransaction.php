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

namespace kim\present\libdb\tests\docs\snippets;

use Closure;
use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\SqlException;
use kim\present\libdb\Transaction;

/** The retry loop of docs/transactions.md ("Retrying"). The page shows the marked region, as it is. */
final class RetryTransaction{
    //# begin retry
    /**
     * Runs the transaction again when it failed for a temporary reason (a deadlock, a lock wait timeout, a dropped
     * connection before anything ran). The body runs again from the start, so it must have no side effects outside
     * the database.
     *
     * @template T
     *
     * @param Closure(Transaction) : Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T>
     * @throws SqlException when the failure is not transient, or the attempts are used up
     */
    public static function run(Database $db, Closure $body, int $attempts = 3) : Generator{
        for($attempt = 1;; ++$attempt){
            try{
                return yield from $db->transaction($body);
            }catch(SqlException $e){
                // isTransient() is never true when isOutcomeUnknown() is: a COMMIT that may have been applied is
                // not run again here. Read the data and decide, see "What to do after an outcome-unknown write"
                if(!$e->isTransient() || $attempt >= $attempts){
                    throw $e;
                }
            }
        }
    }
    //# end retry
}
