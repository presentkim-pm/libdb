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
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;
use pmmp\thread\ThreadSafeArray;
use pocketmine\Server;
use pocketmine\snooze\SleeperHandlerEntry;

/**
 * Runs queries on {@link SqlWorker} threads. Every worker is one slot.
 * Results come back through one shared output array and are handled on the main thread by the server's tick sleeper.
 */
final class ThreadedExecutor implements Executor{
    /** How long waitAll() sleeps on the output array before it checks the workers again, in microseconds. */
    private const int WAIT_MICROSECONDS = 50_000;

    /** @var list<SqlWorker> */
    private array $workers = [];
    /** @var ThreadSafeArray<int, string> */
    private ThreadSafeArray $output;
    private SleeperHandlerEntry $sleeperEntry;
    /** @var array<int, bool> slot => reserved by a transaction */
    private array $reserved = [];
    /** @var array<int, int> slot => queries sent to the worker that have not come back yet */
    private array $load = [];
    /** @var array<int, array{int, string, Closure(QueryResult|list<QueryResult>) : void, Closure(SqlException) : void}> id => slot, sql, callbacks */
    private array $pending = [];
    /** @var list<array{CompiledQuery|list<CompiledQuery>, bool, Closure(QueryResult|list<QueryResult>) : void, Closure(SqlException) : void}> work (query or batch, wrap flag) waiting for a free slot */
    private array $waiting = [];
    private int $nextId = 0;
    private bool $closed = false;

    public function __construct(DatabaseConfig $config){
        $this->output = new ThreadSafeArray();
        $this->sleeperEntry = Server::getInstance()->getTickSleeper()->addNotifier(fn() => $this->collect());
        $serialized = $config->toSerialized();
        for($slot = 0; $slot < $config->workers; ++$slot){
            $worker = new SqlWorker($serialized, $this->output, $this->sleeperEntry);
            if(!$worker->start()){
                $this->close();
                throw new \RuntimeException("Failed to start SQL worker thread");
            }
            $this->workers[] = $worker;
            $this->reserved[$slot] = false;
            $this->load[$slot] = 0;
        }
    }

    public function submit(CompiledQuery $query, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $this->enqueue(
            $query,
            false,
            $slot,
            static function(QueryResult|array $result) use ($query, $onSuccess, $onError) : void{
                if($result instanceof QueryResult){
                    $onSuccess($result);
                }else{
                    $onError(new SqlException("The worker answered a query with a batch result", $query->sql));
                }
            },
            $onError
        );
    }

    public function submitBatch(array $queries, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $this->enqueue(
            $queries,
            $wrap,
            $slot,
            static function(QueryResult|array $result) use ($queries, $onSuccess, $onError) : void{
                if(is_array($result)){
                    $onSuccess($result);
                }else{
                    $onError(new SqlException("The worker answered a batch with a single result", $queries[0]->sql ?? ""));
                }
            },
            $onError
        );
    }

    public function reserve() : ?int{
        $slot = $this->pickFreeSlot();
        if($slot !== null){
            $this->reserved[$slot] = true;
        }
        return $slot;
    }

    public function release(int $slot) : void{
        $this->reserved[$slot] = false;
        while(count($this->waiting) > 0 && ($free = $this->pickFreeSlot()) !== null){
            [$work, $wrap, $onSuccess, $onError] = array_shift($this->waiting);
            $this->dispatch($free, $work, $wrap, $onSuccess, $onError);
        }
    }

    public function waitAll() : void{
        while(true){
            $this->collect();
            if(count($this->pending) === 0){
                //queries still in $waiting cannot make progress while every slot is reserved, so do not block on them
                return;
            }
            $this->output->synchronized(function() : void{
                if(count($this->output) === 0){
                    $this->output->wait(self::WAIT_MICROSECONDS);
                }
            });
            $this->collect();
            $this->failPendingOfDeadWorkers();
        }
    }

    public function close() : void{
        if($this->closed){
            return;
        }
        $this->waitAll();
        $this->closed = true;
        foreach($this->workers as $worker){
            $worker->stop();
            $worker->quit();
        }
        $this->collect();
        Server::getInstance()->getTickSleeper()->removeNotifier($this->sleeperEntry->getNotifierId());
    }

    /** Hands the results that workers have produced to their callbacks. Runs on the main thread only. */
    private function collect() : void{
        while(($message = $this->output->shift()) !== null){
            [$id, $result] = JobCodec::decodeResult($message);
            if(!isset($this->pending[$id])){
                continue;
            }
            [$slot, , $onSuccess, $onError] = $this->pending[$id];
            unset($this->pending[$id]);
            --$this->load[$slot];
            if($result instanceof SqlException){
                $onError($result);
            }else{
                $onSuccess($result);
            }
        }
    }

    /** The unreserved slot with the fewest queries in flight, or null if every slot is reserved. */
    private function pickFreeSlot() : ?int{
        $best = null;
        foreach($this->workers as $slot => $_){
            if($this->reserved[$slot]){
                continue;
            }
            if($best === null || $this->load[$slot] < $this->load[$best]){
                $best = $slot;
            }
        }
        return $best;
    }

    /**
     * @param CompiledQuery|list<CompiledQuery> $work
     * @param Closure(QueryResult|list<QueryResult>) : void $onSuccess
     * @param Closure(SqlException) : void $onError
     */
    private function enqueue(CompiledQuery|array $work, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        if($this->closed){
            throw new \LogicException("Executor is closed");
        }
        if($slot === null){
            $slot = $this->pickFreeSlot();
            if($slot === null){
                $this->waiting[] = [$work, $wrap, $onSuccess, $onError];
                return;
            }
        }elseif(!isset($this->workers[$slot])){
            throw new \InvalidArgumentException("Unknown slot $slot");
        }
        $this->dispatch($slot, $work, $wrap, $onSuccess, $onError);
    }

    /**
     * @param CompiledQuery|list<CompiledQuery> $work
     * @param Closure(QueryResult|list<QueryResult>) : void $onSuccess
     * @param Closure(SqlException) : void $onError
     */
    private function dispatch(int $slot, CompiledQuery|array $work, bool $wrap, Closure $onSuccess, Closure $onError) : void{
        $sql = is_array($work) ? ($work[0]->sql ?? "") : $work->sql;
        $worker = $this->workers[$slot];
        if($worker->isTerminated()){
            $onError(new SqlException("SQL worker thread is not running", $sql));
            return;
        }
        $id = $this->nextId++;
        $this->pending[$id] = [$slot, $sql, $onSuccess, $onError];
        ++$this->load[$slot];
        $worker->enqueue(is_array($work) ? JobCodec::encodeBatchJob($id, $work, $wrap) : JobCodec::encodeJob($id, $work));
    }

    /** Fails the queries of workers that crashed, so that waitAll() cannot wait forever for them. */
    private function failPendingOfDeadWorkers() : void{
        foreach($this->pending as $id => [$slot, $sql, , $onError]){
            if(!$this->workers[$slot]->isTerminated()){
                continue;
            }
            //the worker may have answered just before it ended
            $this->collect();
            if(!isset($this->pending[$id])){
                continue;
            }
            unset($this->pending[$id]);
            --$this->load[$slot];
            $onError(new SqlException("SQL worker thread terminated unexpectedly", $sql));
        }
    }
}
