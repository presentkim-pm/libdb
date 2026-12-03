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
use kim\present\libdb\entity\FlushScheduler;

/** A clock in ticks for the tests of the flush scheduling: tasks run when the test advances the time. */
final class FakeClock{
    public float $now = 1000.0;
    /** How often the scheduled flush ran. */
    public int $flushes = 0;
    /** What the scheduler is told about the last flush. */
    public bool $backingOff = false;
    /** @var array<int, array{float, Closure() : void}> */
    private array $tasks = [];
    private int $nextId = 0;

    /** A scheduler that runs on this clock and counts its flushes. */
    public function scheduler() : FlushScheduler{
        return new FlushScheduler(
            $this->schedule(...),
            function() : void{
                ++$this->flushes;
            },
            fn() : float => $this->now,
            fn() : bool => $this->backingOff
        );
    }

    /**
     * @param Closure() : void $run
     *
     * @return Closure() : void cancels the task
     */
    public function schedule(int $ticks, Closure $run) : Closure{
        $id = $this->nextId++;
        $this->tasks[$id] = [$this->now + $ticks * 0.05, $run];
        return function() use ($id) : void{
            unset($this->tasks[$id]);
        };
    }

    public function advanceTicks(int $ticks) : void{
        for($i = 0; $i < $ticks; ++$i){
            $this->now += 0.05;
            foreach($this->tasks as $id => [$due, $run]){
                if($due <= $this->now + 1e-9){
                    unset($this->tasks[$id]);
                    $run();
                }
            }
        }
    }
}
