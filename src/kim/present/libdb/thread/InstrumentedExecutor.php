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
use kim\present\libdb\DatabaseException;
use kim\present\libdb\QueryResult;
use kim\present\libdb\Telemetry;

/**
 * Wraps an executor and tells the {@link Telemetry} how long every query took and whether it failed.
 *
 * @internal
 */
final class InstrumentedExecutor implements Executor{
    /** @param Closure() : float $clock the time in milliseconds */
    public function __construct(
        private readonly Executor $inner,
        private readonly Telemetry $telemetry,
        private readonly Closure $clock
    ){}

    public function submit(CompiledQuery $query, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $start = ($this->clock)();
        $this->inner->submit(
            $query,
            $slot,
            function(QueryResult $result) use ($query, $start, $onSuccess) : void{
                $this->telemetry->queryFinished($query->sql, ($this->clock)() - $start, null);
                $onSuccess($result);
            },
            function(DatabaseException $error) use ($query, $start, $onError) : void{
                $this->telemetry->queryFinished($query->sql, ($this->clock)() - $start, $error);
                $onError($error);
            }
        );
    }

    public function submitBatch(array $queries, bool $wrap, ?int $slot, Closure $onSuccess, Closure $onError) : void{
        $start = ($this->clock)();
        $sql = ($queries[0]->sql ?? "") . (count($queries) > 1 ? " (+" . (count($queries) - 1) . " more)" : "");
        $this->inner->submitBatch(
            $queries,
            $wrap,
            $slot,
            function(array $results) use ($sql, $start, $onSuccess) : void{
                $this->telemetry->queryFinished($sql, ($this->clock)() - $start, null);
                $onSuccess($results);
            },
            function(DatabaseException $error) use ($sql, $start, $onError) : void{
                $this->telemetry->queryFinished($sql, ($this->clock)() - $start, $error);
                $onError($error);
            }
        );
    }

    public function reserve() : ?int{
        return $this->inner->reserve();
    }

    public function hasFreeSlot() : bool{
        return $this->inner->hasFreeSlot();
    }

    public function poll() : void{
        $this->inner->poll();
    }

    public function release(int $slot) : void{
        $this->inner->release($slot);
    }

    public function waitAll() : void{
        $this->inner->waitAll();
    }

    public function close() : void{
        $this->inner->close();
    }

    public function getWaitingCount() : int{
        return $this->inner->getWaitingCount();
    }

    public function getWorkerLoad() : array{
        return $this->inner->getWorkerLoad();
    }
}
