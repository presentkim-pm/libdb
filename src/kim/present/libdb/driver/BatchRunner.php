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
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;

/**
 * The shared logic of {@link Driver::executeBatch()}.
 *
 * @internal
 */
final class BatchRunner{
    private function __construct(){}

    /**
     * Runs the queries in order on the driver. With $wrap, they run between $begin and COMMIT, and everything is
     * rolled back when one of them fails. Without it, they run in a savepoint of the open transaction.
     *
     * @param list<CompiledQuery> $queries
     *
     * @return list<QueryResult>
     * @throws SqlException with the failed SQL attached
     */
    public static function run(Driver $driver, array $queries, bool $wrap, string $begin) : array{
        if(!$wrap){
            //inside the open transaction: a savepoint keeps the batch all-or-nothing without ending that transaction
            $driver->execute(new CompiledQuery("SAVEPOINT libdb_batch", [], QueryMode::GENERIC));
            try{
                $results = self::runAll($driver, $queries);
                $driver->execute(new CompiledQuery("RELEASE SAVEPOINT libdb_batch", [], QueryMode::GENERIC));
                return $results;
            }catch(SqlException $e){
                try{
                    $driver->execute(new CompiledQuery("ROLLBACK TO SAVEPOINT libdb_batch", [], QueryMode::GENERIC));
                    $driver->execute(new CompiledQuery("RELEASE SAVEPOINT libdb_batch", [], QueryMode::GENERIC));
                }catch(SqlException){
                    //the original error is the one worth reporting
                }
                throw $e;
            }
        }
        $driver->execute(new CompiledQuery($begin, [], QueryMode::GENERIC));
        try{
            $results = self::runAll($driver, $queries);
            $driver->execute(new CompiledQuery("COMMIT", [], QueryMode::GENERIC));
            return $results;
        }catch(SqlException $e){
            try{
                $driver->execute(new CompiledQuery("ROLLBACK", [], QueryMode::GENERIC));
            }catch(SqlException){
                //the original error is the one worth reporting
            }
            throw $e;
        }
    }

    /**
     * @param list<CompiledQuery> $queries
     *
     * @return list<QueryResult>
     */
    private static function runAll(Driver $driver, array $queries) : array{
        $results = [];
        foreach($queries as $query){
            $results[] = $driver->execute($query);
        }
        return $results;
    }
}
