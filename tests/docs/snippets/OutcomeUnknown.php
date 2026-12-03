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

use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\SqlException;
use kim\present\libdb\Transaction;

/** The recipe "A lost COMMIT on a coin transfer" of docs/errors.md. The page shows the marked region, as it is. */
final class OutcomeUnknown{
    //# begin transfer
    /**
     * Moves coins exactly once. Returns true when the transfer happened and false when it certainly did not: call it
     * again with the same $operation (the idempotency key: make it once, reuse it for every retry).
     *
     * @return Generator<mixed, mixed, mixed, bool>
     * @throws SqlException
     */
    public static function transfer(Database $db, string $operation, string $from, string $to, int $amount) : Generator{
        try{
            yield from $db->transaction(function(Transaction $tx) use ($operation, $from, $to, $amount) : Generator{
                // the unique key of "transfers" makes the transfer happen once: a second attempt fails here with a
                // unique violation
                yield from $tx->raw(
                    "INSERT INTO transfers (id, source, target, amount) VALUES (?, ?, ?, ?)",
                    [$operation, $from, $to, $amount]
                )->run();
                yield from $tx->raw("UPDATE wallets SET coins = coins - ? WHERE owner = ?", [$amount, $from])->run();
                yield from $tx->raw("UPDATE wallets SET coins = coins + ? WHERE owner = ?", [$amount, $to])->run();
            });
            return true;
        }catch(SqlException $e){
            if(!$e->isOutcomeUnknown()){
                throw $e;
            }
            // the COMMIT may have gone through: the row of this operation tells
            $done = yield from $db->raw("SELECT COUNT(*) FROM transfers WHERE id = ?", [$operation])->fetchValue();
            return $done === 1; // true: it happened, do not repeat it. false: it did not, run it again
        }
    }
    //# end transfer
}
