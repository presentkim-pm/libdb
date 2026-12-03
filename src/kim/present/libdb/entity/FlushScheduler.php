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

namespace kim\present\libdb\entity;

use Closure;

/**
 * Decides when the tick flush of the database runs: a task with a delay of 0 ticks, which PocketMine runs at the start of the next tick after a change, a growing delay after a temporary
 * failure. A change that arrives while a retry is waiting does not have to wait for the whole delay, but it never
 * brings the flush closer than {@link MIN_GAP_SECONDS} to the failure, so a database that is down is tried about once
 * a second at most however much the server changes.
 *
 * @internal
 */
final class FlushScheduler{
    /** The shortest time between a failed flush and the next attempt, whatever the reason for it. */
    public const float MIN_GAP_SECONDS = 1.0;
    private const float SECONDS_PER_TICK = 0.05;

    /** @var (Closure() : void)|null cancels the scheduled flush */
    private ?Closure $cancel = null;
    private ?float $due = null;
    private float $lastFailureAt = 0.0;

    /**
     * @param Closure(int, Closure() : void) : (Closure() : void) $schedule runs the callback after the given number of
     *                                                                       ticks and returns a function that cancels it
     * @param Closure() : void                                    $flush    the flush to run
     * @param Closure() : float                                   $clock    the time in seconds
     * @param Closure() : bool                                    $isBackingOff whether the last flush failed and no
     *                                                                       later one has succeeded
     */
    public function __construct(
        private readonly Closure $schedule,
        private readonly Closure $flush,
        private readonly Closure $clock,
        private readonly Closure $isBackingOff
    ){}

    /** There is something to flush: do it on the next tick, or as soon as a retry may run. */
    public function requestSoon() : void{
        $now = ($this->clock)();
        $due = $now;
        if(($this->isBackingOff)()){
            $due = max($due, $this->lastFailureAt + self::MIN_GAP_SECONDS);
        }
        $this->scheduleAt($due, $now);
    }

    /** The last flush failed for a temporary reason: try again after the delay. */
    public function retryAfter(int $ticks) : void{
        $now = ($this->clock)();
        $this->lastFailureAt = $now;
        // everything that waits is part of this retry, so a flush scheduled before the failure is replaced
        $this->stop();
        $this->scheduleAt($now + $ticks * self::SECONDS_PER_TICK, $now);
    }

    /** Cancels what is scheduled. */
    public function stop() : void{
        $this->cancel?->__invoke();
        $this->cancel = null;
        $this->due = null;
    }

    private function scheduleAt(float $due, float $now) : void{
        if($this->due !== null && $this->due <= $due){
            return;
        }
        $this->cancel?->__invoke();
        $this->due = $due;
        $ticks = max(0, (int) ceil(($due - $now) / self::SECONDS_PER_TICK - 1e-6));
        $this->cancel = ($this->schedule)($ticks, function() : void{
            $this->cancel = null;
            $this->due = null;
            ($this->flush)();
        });
    }
}
