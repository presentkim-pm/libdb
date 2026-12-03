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

namespace kim\present\libdb\tests\docs;

use kim\present\libdb\CompiledQuery;
use kim\present\libdb\driver\Driver;
use kim\present\libdb\driver\SqliteDriver;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;

/**
 * A SQLite connection for the recipes of the docs. Its next COMMIT can be "lost" like on MySQL error 2013 (the
 * statement fails with isOutcomeUnknown(), and the server either did apply it or did not), and a statement can be run
 * as if another server had sent it just before the next INSERT.
 */
final class FaultyDriver implements Driver{
    /** @var null|bool null: commits work, true: the lost COMMIT was applied first, false: it was not */
    private ?bool $loseNext = null;
    /** @var null|callable() : void run once, before the next statement that starts with INSERT */
    private $beforeInsert = null;

    public function __construct(private readonly SqliteDriver $inner){}

    /** Loses the next COMMIT; $applied says whether the server had applied it. */
    public function loseNextCommit(bool $applied) : void{
        $this->loseNext = $applied;
    }

    /**
     * Runs $sql on the connection right before the next INSERT: another server that wins the race for the row.
     *
     * @param string $sql
     */
    public function otherServerInsertsBeforeTheNextInsert(string $sql) : void{
        $this->beforeInsert = function() use ($sql) : void{
            $this->inner->execute(new CompiledQuery($sql, [], QueryMode::CHANGE));
        };
    }

    public function execute(CompiledQuery $query) : QueryResult{
        $this->runHook([$query]);
        if($query->sql === "COMMIT" && $this->loseNext !== null){
            $applied = $this->loseNext;
            $this->loseNext = null;
            if($applied){
                $this->inner->execute($query);
            }else{
                //the connection broke before the server saw the COMMIT: the transaction is gone with it
                $this->inner->execute(new CompiledQuery("ROLLBACK", [], $query->mode));
            }
            throw SqlException::fromMysql("Lost connection to MySQL server during query", "COMMIT", 2013, null, true);
        }
        return $this->inner->execute($query);
    }

    public function executeBatch(array $queries, bool $wrap) : array{
        $this->runHook($queries);
        return $this->inner->executeBatch($queries, $wrap);
    }

    /** @param list<CompiledQuery> $queries */
    private function runHook(array $queries) : void{
        if($this->beforeInsert === null){
            return;
        }
        foreach($queries as $query){
            if(str_starts_with($query->sql, "INSERT")){
                $hook = $this->beforeInsert;
                $this->beforeInsert = null;
                $hook();
                return;
            }
        }
    }

    public function close() : void{
        $this->inner->close();
    }
}
