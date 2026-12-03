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

use Closure;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\Database;
use kim\present\libdb\DialectType;
use kim\present\libdb\driver\SqliteDriver;
use kim\present\libdb\SqlException;
use kim\present\libdb\thread\Executor;
use ReflectionClass;

/**
 * An executor with two connections to one SQLite file where nothing runs until the test says so: `step()` makes a
 * worker run its next job, `deliver()` hands the results back. It reproduces the interleavings of a MySQL pool with
 * several workers, where a query can overtake a write that was sent before it.
 */
final class StepExecutor implements Executor{
    /** @var list<SqliteDriver> */
    private array $drivers;
    /** @var array<int, list<Closure(SqliteDriver) : (Closure() : void)>> a job runs the work and returns the delivery */
    private array $queues = [0 => [], 1 => []];
    /** @var list<array{int, Closure() : void}> results that wait to be delivered */
    private array $out = [];
    /** @var array<int, int> */
    private array $load = [0 => 0, 1 => 0];
    /** @var array<int, bool> */
    private array $reserved = [0 => false, 1 => false];

    public function __construct(string $file){
        $this->drivers = [new SqliteDriver($file), new SqliteDriver($file)];
    }

    /** Opens a database that sends its queries to the executor. */
    public static function database(StepExecutor $executor) : Database{
        $reflection = new ReflectionClass(Database::class);
        $database = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($database, $executor, DialectType::SQLITE);
        return $database;
    }

    public function submit(CompiledQuery $query, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $slot ??= $this->pick() ?? throw new \LogicException("Every slot is reserved");
        $this->load[$slot]++;
        $this->queues[$slot][] = static function(SqliteDriver $driver) use ($query, $onSuccess, $onError) : Closure{
            try{
                $result = $driver->execute($query);
            }catch(SqlException $e){
                return static function() use ($onError, $e) : void{
                    $onError($e);
                };
            }
            return static function() use ($onSuccess, $result) : void{
                $onSuccess($result);
            };
        };
    }

    public function submitBatch(array $queries, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $slot ??= $this->pick() ?? throw new \LogicException("Every slot is reserved");
        $this->load[$slot]++;
        $this->queues[$slot][] = static function(SqliteDriver $driver) use ($queries, $wrap, $onSuccess, $onError) : Closure{
            try{
                $results = $driver->executeBatch($queries, $wrap);
            }catch(SqlException $e){
                return static function() use ($onError, $e) : void{
                    $onError($e);
                };
            }
            return static function() use ($onSuccess, $results) : void{
                $onSuccess($results);
            };
        };
    }

    public function reserve() : ?int{
        $slot = $this->pick();
        if($slot !== null){
            $this->reserved[$slot] = true;
        }
        return $slot;
    }

    public function hasFreeSlot() : bool{
        return $this->pick() !== null;
    }

    public function poll() : void{
    }

    public function getWaitingCount() : int{
        return 0;
    }

    public function getWorkerLoad() : array{
        return array_values($this->load);
    }

    public function release(int $slot) : void{
        $this->reserved[$slot] = false;
    }

    public function waitAll() : void{
        $this->drain([0, 1]);
    }

    public function close() : void{
        foreach($this->drivers as $driver){
            $driver->close();
        }
    }

    /** Whether the slot has a job that was not run yet. */
    public function hasJob(int $slot) : bool{
        return $this->queues[$slot] !== [];
    }

    /** Lets the worker of the slot run its next job. The result waits for {@link deliver()}. */
    public function step(int $slot) : void{
        $job = array_shift($this->queues[$slot]);
        if($job === null){
            return;
        }
        $this->out[] = [$slot, $job($this->drivers[$slot])];
    }

    /** Hands back the results of one slot, in the order they were produced. */
    public function deliver(int $slot) : void{
        $keep = [];
        $deliver = [];
        foreach($this->out as $entry){
            if($entry[0] === $slot){
                $deliver[] = $entry[1];
            }else{
                $keep[] = $entry;
            }
        }
        $this->out = $keep;
        foreach($deliver as $callback){
            $this->load[$slot]--;
            $callback();
        }
    }

    /**
     * Runs everything until no job is left: the slots in the order given, one job at a time, delivering the results
     * after each round.
     *
     * @param list<int> $order
     */
    public function drain(array $order) : void{
        while($this->out !== [] || $this->queues[0] !== [] || $this->queues[1] !== []){
            foreach($order as $slot){
                $this->step($slot);
            }
            foreach($order as $slot){
                $this->deliver($slot);
            }
        }
    }

    private function pick() : ?int{
        $best = null;
        foreach([0, 1] as $slot){
            if($this->reserved[$slot]){
                continue;
            }
            if($best === null || $this->load[$slot] < $this->load[$best]){
                $best = $slot;
            }
        }
        return $best;
    }
}
