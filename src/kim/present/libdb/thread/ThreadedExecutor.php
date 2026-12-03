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
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\SqlException;
use pmmp\thread\ThreadSafeArray;
use pocketmine\Server;
use pocketmine\snooze\SleeperHandlerEntry;
use Throwable;

/**
 * Runs queries on {@link SqlWorker} threads. Every worker is one slot.
 * Results come back through one shared output array and are handled on the main thread by the server's tick sleeper.
 *
 * A worker that dies is noticed by {@link poll()} (and by every collect): the queries it was running fail at once, its
 * slot gets a new worker, and a slot whose workers keep dying is taken out of service.
 *
 * @internal
 */
final class ThreadedExecutor implements Executor{
    /** How long waitAll() sleeps on the output array before it checks the workers again, in microseconds. */
    private const int WAIT_MICROSECONDS = 50_000;
    /** How many times the worker of one slot is replaced in a row before the slot is given up. */
    private const int MAX_RESTARTS = 3;
    /** A replacement that survives this long, in seconds, gives the slot its restarts back. */
    private const float HEALTHY_SECONDS = 600.0;

    /** @var array<int, SqlWorker> slot => worker */
    private array $workers = [];
    /** @var ThreadSafeArray<int, string> */
    private ThreadSafeArray $output;
    private SleeperHandlerEntry $sleeperEntry;
    private readonly string $serializedConfig;
    /** @var array<int, bool> slot => reserved by a transaction */
    private array $reserved = [];
    /** @var array<int, bool> slot => reserved, but its worker was replaced, so its transaction is lost */
    private array $broken = [];
    /** @var array<int, bool> slot => given up after too many crashes */
    private array $dead = [];
    private readonly RestartBudget $restarts;
    /** @var array<int, int> slot => queries sent to the worker that have not come back yet */
    private array $load = [];
    /** @var array<int, array{int, string, Closure(QueryResult|list<QueryResult>) : void, Closure(DatabaseException) : void}> id => slot, sql, callbacks */
    private array $pending = [];
    /** @var list<array{CompiledQuery|list<CompiledQuery>, bool, Closure(QueryResult|list<QueryResult>) : void, Closure(DatabaseException) : void}> work (query or batch, wrap flag) waiting for a free slot */
    private array $waiting = [];
    /** @var list<Throwable> errors thrown by callbacks that nobody has seen yet */
    private array $errors = [];
    private int $nextId = 0;
    private bool $closed = false;
    private bool $closing = false;

    /**
     * @param Closure(string, ?Throwable) : void|null $logger receives restarts of workers and errors thrown by callbacks;
     *                                                        without it, the first error of a callback is rethrown
     *                                                        after the remaining results were delivered
     */
    public function __construct(
        private readonly DatabaseConfig $config,
        private readonly ?Closure $logger = null
    ){
        $this->restarts = new RestartBudget(self::MAX_RESTARTS, self::HEALTHY_SECONDS);
        $this->output = new ThreadSafeArray();
        $this->sleeperEntry = Server::getInstance()->getTickSleeper()->addNotifier(fn() => $this->collect());
        $this->serializedConfig = $config->toSerialized();
        for($slot = 0; $slot < $config->workers; ++$slot){
            try{
                $this->workers[] = $this->startWorker();
            }catch(Throwable $e){
                $this->close();
                throw new \RuntimeException("Failed to start SQL worker thread", 0, $e);
            }
            $this->reserved[$slot] = false;
            $this->broken[$slot] = false;
            $this->dead[$slot] = false;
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

    public function hasFreeSlot() : bool{
        return $this->pickFreeSlot() !== null;
    }

    public function release(int $slot) : void{
        $this->reserved[$slot] = false;
        $this->broken[$slot] = false;
        $this->dispatchWaiting();
        $this->throwUnseenErrors();
    }

    public function poll() : void{
        $this->collect();
    }

    public function waitAll() : void{
        while(true){
            $this->collect();
            //answers may have released slots or started new work, so look again before deciding that nothing is left.
            //queries still in $waiting cannot make progress while every slot is reserved, so do not block on them
            $this->dispatchWaiting();
            if(count($this->pending) === 0){
                $this->throwUnseenErrors();
                return;
            }
            $this->output->synchronized(function() : void{
                if(count($this->output) === 0){
                    $this->output->wait(self::WAIT_MICROSECONDS);
                }
            });
        }
    }

    public function close() : void{
        if($this->closed){
            return;
        }
        $this->waitAll();
        $this->closed = true;
        $this->closing = true;
        $waiting = $this->waiting;
        $this->waiting = [];
        foreach($waiting as [, , , $onError]){
            $this->invoke($onError, new DatabaseClosedException());
        }
        foreach($this->workers as $worker){
            $worker->stop();
            $worker->quit();
        }
        $this->collect();
        Server::getInstance()->getTickSleeper()->removeNotifier($this->sleeperEntry->getNotifierId());
    }

    /**
     * @throws \RuntimeException if the thread cannot be started
     */
    private function startWorker() : SqlWorker{
        $worker = new SqlWorker($this->serializedConfig, $this->output, $this->sleeperEntry);
        if(!$worker->start()){
            throw new \RuntimeException("Failed to start SQL worker thread");
        }
        return $worker;
    }

    /**
     * Hands the results that workers have produced to their callbacks and replaces the workers that died.
     * A callback that throws does not stop the others: the error is logged, or rethrown at the end without a logger.
     * Runs on the main thread only.
     */
    private function collect() : void{
        $this->drain();
        if(!$this->closing){
            foreach($this->workers as $slot => $worker){
                if(!$this->dead[$slot] && $worker->isTerminated()){
                    $this->handleDeadWorker($slot);
                }
            }
        }
        $this->throwUnseenErrors();
    }

    private function drain() : void{
        while(($message = $this->output->shift()) !== null){
            try{
                [$id, $result] = JobCodec::decodeResult($message);
            }catch(\InvalidArgumentException $e){
                $this->errors[] = $e;
                continue;
            }
            if(!isset($this->pending[$id])){
                continue;
            }
            [$slot, , $onSuccess, $onError] = $this->pending[$id];
            unset($this->pending[$id]);
            --$this->load[$slot];
            if($result instanceof SqlException){
                $this->invoke($onError, $result);
            }else{
                $this->invoke($onSuccess, $result);
            }
        }
    }

    /**
     * Fails what the dead worker was running, gives the slot a new worker and runs the queries that waited for it.
     * A query that was running may have been applied, so its failure says that the outcome is unknown.
     */
    private function handleDeadWorker(int $slot) : void{
        //the worker may have answered just before it ended
        $this->drain();
        $failed = [];
        foreach($this->pending as $id => [$pendingSlot, $sql, , $onError]){
            if($pendingSlot === $slot){
                $failed[] = [$sql, $onError];
                unset($this->pending[$id]);
            }
        }
        $this->load[$slot] = 0;
        try{
            $this->workers[$slot]->quit();
        }catch(Throwable){
            //it is gone anyway
        }
        if($this->reserved[$slot]){
            //a transaction holds this slot, and its connection with it. The new connection must not run the rest of
            //that transaction as separate statements, so the slot refuses queries until the transaction is released
            $this->broken[$slot] = true;
        }
        if($this->restarts->tryRestart($slot, hrtime(true) / 1e9)){
            try{
                $this->workers[$slot] = $this->startWorker();
                $this->log("SQL worker $slot died and was restarted (" . $this->restarts->used($slot) . "/" . self::MAX_RESTARTS . ")");
            }catch(Throwable $e){
                $this->dead[$slot] = true;
                $this->log("SQL worker $slot died and could not be restarted: " . $e->getMessage(), $e);
            }
        }else{
            $this->dead[$slot] = true;
            $this->log("SQL worker $slot died too often and is out of service");
        }
        foreach($failed as [$sql, $onError]){
            $this->invoke($onError, new SqlException(
                "SQL worker thread terminated unexpectedly, the query may or may not have run",
                $sql,
                null,
                "worker",
                false,
                true
            ));
        }
        if(!in_array(false, $this->dead, true)){
            //no worker left that could ever take the waiting work
            $waiting = $this->waiting;
            $this->waiting = [];
            foreach($waiting as [$work, , , $onError]){
                $this->invoke($onError, SqlException::workerUnavailable(
                    "No SQL worker thread is left running",
                    is_array($work) ? ($work[0]->sql ?? "") : $work->sql
                ));
            }
            return;
        }
        $this->dispatchWaiting();
    }

    /** Sends the waiting work to the slots that became free. */
    private function dispatchWaiting() : void{
        while(count($this->waiting) > 0 && ($free = $this->pickFreeSlot()) !== null){
            [$work, $wrap, $onSuccess, $onError] = array_shift($this->waiting);
            $this->dispatch($free, $work, $wrap, $onSuccess, $onError);
        }
    }

    /**
     * Runs a callback so that an exception from it cannot stop the delivery of the other results.
     *
     * @template T
     *
     * @param Closure(T) : void $callback
     * @param T                 $argument
     */
    private function invoke(Closure $callback, mixed $argument) : void{
        try{
            $callback($argument);
        }catch(Throwable $e){
            $this->errors[] = $e;
        }
    }

    /** Logs the errors that callbacks threw, or without a logger throws the first of them. */
    private function throwUnseenErrors() : void{
        if(count($this->errors) === 0){
            return;
        }
        $errors = $this->errors;
        $this->errors = [];
        if($this->logger === null){
            throw $errors[0];
        }
        foreach($errors as $error){
            $this->log("A query callback threw " . $error::class . ": " . $error->getMessage(), $error);
        }
    }

    private function log(string $message, ?Throwable $error = null) : void{
        if($this->logger !== null){
            ($this->logger)($message, $error);
        }
    }

    /** The unreserved slot with the fewest queries in flight, or null if every slot is reserved or out of order. */
    private function pickFreeSlot() : ?int{
        $best = null;
        foreach($this->workers as $slot => $worker){
            if($this->reserved[$slot] || $this->dead[$slot] || $worker->isTerminated()){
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
     * @param Closure(DatabaseException) : void $onError
     */
    private function enqueue(CompiledQuery|array $work, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $sql = is_array($work) ? ($work[0]->sql ?? "") : $work->sql;
        if($this->closed){
            $onError(new DatabaseClosedException());
            return;
        }
        if(QueuePolicy::rejects($slot, count($this->pending) + count($this->waiting), $this->config->queueLimit)){
            $onError(new SqlException(
                "Too many queries are waiting for the database (queue-limit is " . $this->config->queueLimit . ")",
                $sql,
                null,
                "queue-limit",
                true
            ));
            return;
        }
        if($slot === null){
            if(!in_array(false, $this->dead, true)){
                $onError(SqlException::workerUnavailable("No SQL worker thread is left running", $sql));
                return;
            }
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
     * @param Closure(DatabaseException) : void $onError
     */
    private function dispatch(int $slot, CompiledQuery|array $work, bool $wrap, Closure $onSuccess, Closure $onError) : void{
        $sql = is_array($work) ? ($work[0]->sql ?? "") : $work->sql;
        if($this->broken[$slot]){
            $onError(SqlException::workerUnavailable(
                "The connection of this transaction was lost, the transaction is aborted",
                $sql
            ));
            return;
        }
        $worker = $this->workers[$slot];
        if($this->dead[$slot] || $worker->isTerminated()){
            //poll() replaces the worker, this query is not run
            $onError(SqlException::workerUnavailable("SQL worker thread is not running", $sql));
            return;
        }
        $id = $this->nextId++;
        $this->pending[$id] = [$slot, $sql, $onSuccess, $onError];
        ++$this->load[$slot];
        $worker->enqueue(is_array($work) ? JobCodec::encodeBatchJob($id, $work, $wrap) : JobCodec::encodeJob($id, $work));
    }

    public function getWaitingCount() : int{
        return count($this->waiting);
    }

    public function getWorkerLoad() : array{
        return array_values($this->load);
    }
}
