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

namespace kim\present\libdb\thread;

use Closure;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\driver\Driver;
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\SqlException;

/**
 * Runs every query synchronously in the current thread on a single driver (slot 0).
 * Meant for tests and tools: the callbacks are called before submit() returns.
 *
 * @internal
 */
final class DirectExecutor implements Executor{
    private bool $reserved = false;
    /** @var list<array{Closure() : void, Closure(DatabaseException) : void}> queries that arrived while the only slot was reserved: run, fail */
    private array $waiting = [];
    private bool $closed = false;

    public function __construct(private readonly Driver $driver){}

    public function submit(CompiledQuery $query, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        if($this->closed){
            $onError(new DatabaseClosedException());
            return;
        }
        if($slot === null && $this->reserved){
            $this->waiting[] = [fn() => $this->submit($query, null, $onSuccess, $onError), $onError];
            return;
        }
        try{
            $result = $this->driver->execute($query);
        }catch(SqlException $e){
            $onError($e);
            return;
        }
        $onSuccess($result);
    }

    public function submitBatch(array $queries, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        if($this->closed){
            $onError(new DatabaseClosedException());
            return;
        }
        if($slot === null && $this->reserved){
            $this->waiting[] = [fn() => $this->submitBatch($queries, $wrap, null, $onSuccess, $onError), $onError];
            return;
        }
        try{
            $results = $this->driver->executeBatch($queries, $wrap);
        }catch(SqlException $e){
            $onError($e);
            return;
        }
        $onSuccess($results);
    }

    public function reserve() : ?int{
        if($this->reserved){
            return null;
        }
        $this->reserved = true;
        return 0;
    }

    public function hasFreeSlot() : bool{
        return !$this->reserved;
    }

    public function poll() : void{
        //everything runs synchronously, there is nothing to collect
    }

    public function release(int $slot) : void{
        $this->reserved = false;
        while(!$this->closed && !$this->reserved && ($next = array_shift($this->waiting)) !== null){
            $next[0]();
        }
    }

    public function waitAll() : void{
        //everything has already run synchronously
    }

    public function close() : void{
        if($this->closed){
            return;
        }
        $this->closed = true;
        $waiting = $this->waiting;
        $this->waiting = [];
        foreach($waiting as [, $onError]){
            $onError(new DatabaseClosedException());
        }
        $this->driver->close();
    }

    public function getWaitingCount() : int{
        return count($this->waiting);
    }

    public function getWorkerLoad() : array{
        return [0];
    }
}
