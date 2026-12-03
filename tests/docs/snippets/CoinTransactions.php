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

use DomainException;
use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\tests\dsl\Users;
use kim\present\libdb\Transaction;

/** The transaction examples of docs/transactions.md. The page shows the marked regions, as they are. */
final class CoinTransactions{
    //# begin move
    /** Moves 50 coins from Steve to Alex in one transaction. Returns 50. */
    public static function move(Database $db, Users $u) : Generator{
        return yield from $db->transaction(function(Transaction $tx) use ($u) : Generator{
            yield from $tx->update($u)->set($u->coins, $u->coins->minus(50))->where($u->name->eq("Steve"))->execute();
            yield from $tx->update($u)->set($u->coins, $u->coins->plus(50))->where($u->name->eq("Alex"))->execute();
            return 50; // becomes the result of transaction()
        });
    }
    //# end move

    //# begin spend
    /** Takes 50 coins from Steve, if he has them: the row is locked until the end of the transaction. */
    public static function spend(Database $db, Users $u) : Generator{
        yield from $db->transaction(function(Transaction $tx) use ($u) : Generator{
            $coins = yield from $tx->select($u, $u->coins)->where($u->name->eq("Steve"))->forUpdate()->fetchValue();
            if($coins === null || $coins < 50){
                throw new DomainException("Not enough coins"); // rolls back, and your catch sees it
            }
            yield from $tx->update($u)->set($u->coins, $u->coins->minus(50))->where($u->name->eq("Steve"))->execute();
        });
    }
    //# end spend
}
