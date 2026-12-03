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
use kim\present\libdb\DatabaseException;
use kim\present\libdb\DialectType;
use kim\present\libdb\driver\SqliteDriver;
use kim\present\libdb\SqlException;
use kim\present\libdb\thread\Executor;
use LogicException;
use ReflectionClass;
use Throwable;

/**
 * An executor with several connections to one SQLite file where every job waits until the test runs it (`run()`) or
 * fails it (`run($match, $error)`). Jobs are picked by a part of their SQL. It reproduces the interleavings of a
 * server with several workers (or one worker with a reserved slot) one step at a time.
 */
final class GateExecutor implements Executor{
    /** @var array<int, SqliteDriver> */
    private array $drivers = [];
    /** @var list<array{int, string, Closure(SqliteDriver) : void, Closure(DatabaseException) : void}> */
    private array $jobs = [];
    /** @var array<int, bool> */
    public array $reserved = [];
    /** @var array<int, int> */
    private array $load = [];

    public function __construct(string $file, int $slots = 2){
        for($i = 0; $i < $slots; $i++){
            $this->drivers[$i] = new SqliteDriver($file);
            $this->reserved[$i] = false;
            $this->load[$i] = 0;
        }
    }

    public static function database(GateExecutor $executor) : Database{
        $reflection = new ReflectionClass(Database::class);
        $database = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($database, $executor, DialectType::SQLITE);
        return $database;
    }

    public function submit(CompiledQuery $query, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $slot ??= $this->pick() ?? 0;
        $this->load[$slot]++;
        $this->jobs[] = [$slot, $query->sql, function(SqliteDriver $driver) use ($query, $onSuccess, $onError, $slot) : void{
            $this->load[$slot]--;
            try{
                $result = $driver->execute($query);
            }catch(SqlException $e){
                $onError($e);
                return;
            }
            $onSuccess($result);
        }, function(DatabaseException $e) use ($onError, $slot) : void{
            $this->load[$slot]--;
            $onError($e);
        }];
    }

    public function submitBatch(array $queries, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $slot ??= $this->pick() ?? 0;
        $this->load[$slot]++;
        $label = "BATCH[" . implode(" | ", array_map(static fn(CompiledQuery $q) : string => $q->sql, $queries)) . "]";
        $this->jobs[] = [$slot, $label, function(SqliteDriver $driver) use ($queries, $wrap, $onSuccess, $onError, $slot) : void{
            $this->load[$slot]--;
            try{
                $results = $driver->executeBatch($queries, $wrap);
            }catch(SqlException $e){
                $onError($e);
                return;
            }
            $onSuccess($results);
        }, function(DatabaseException $e) use ($onError, $slot) : void{
            $this->load[$slot]--;
            $onError($e);
        }];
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

    public function release(int $slot) : void{
        $this->reserved[$slot] = false;
    }

    public function waitAll() : void{
        $this->runAll();
    }

    public function close() : void{
        foreach($this->drivers as $driver){
            $driver->close();
        }
    }

    public function getWaitingCount() : int{
        return count($this->jobs);
    }

    public function getWorkerLoad() : array{
        return array_values($this->load);
    }

    /** Whether a waiting job has the text in its SQL. */
    public function has(string $match) : bool{
        foreach($this->jobs as [, $label]){
            if(str_contains($label, $match)){
                return true;
            }
        }
        return false;
    }

    /** Runs the first job whose SQL contains the text, or fails it with the error. */
    public function run(string $match = "", ?DatabaseException $fail = null) : void{
        foreach($this->jobs as $index => [$slot, $label, $run, $failJob]){
            if($match === "" || str_contains($label, $match)){
                array_splice($this->jobs, $index, 1);
                if($fail !== null){
                    $failJob($fail);
                }else{
                    $run($this->drivers[$slot]);
                }
                return;
            }
        }
        throw new LogicException("No waiting job matches " . $match);
    }

    public function runAll() : void{
        while($this->jobs !== []){
            $this->run();
        }
    }

    private function pick() : ?int{
        $best = null;
        foreach($this->reserved as $slot => $reserved){
            if($reserved){
                continue;
            }
            if($best === null || $this->load[$slot] < $this->load[$best]){
                $best = $slot;
            }
        }
        return $best;
    }
}
