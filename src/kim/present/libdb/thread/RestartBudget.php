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

/**
 * How often the worker of a slot may be replaced. A worker that keeps dying is given up after a few restarts, but one
 * that ran without trouble for a while gets a fresh budget, so a crash every few days never takes a slot out of service.
 *
 * @internal
 */
final class RestartBudget{
    /** @var array<int, int> slot => restarts since the last healthy period */
    private array $used = [];
    /** @var array<int, float> slot => when the worker of the slot was last replaced */
    private array $lastRestartAt = [];

    /**
     * @param int   $maxRestarts    how many replacements in a row a slot gets
     * @param float $healthySeconds how long a replacement worker has to survive for the count to start again
     */
    public function __construct(private readonly int $maxRestarts, private readonly float $healthySeconds){}

    /**
     * Asks to replace the worker of the slot, which has just died.
     *
     * @param float $now the time in seconds
     *
     * @return bool whether a replacement may be started
     */
    public function tryRestart(int $slot, float $now) : bool{
        if(isset($this->lastRestartAt[$slot]) && $now - $this->lastRestartAt[$slot] >= $this->healthySeconds){
            $this->used[$slot] = 0;
        }
        if(($this->used[$slot] ?? 0) >= $this->maxRestarts){
            return false;
        }
        $this->used[$slot] = ($this->used[$slot] ?? 0) + 1;
        $this->lastRestartAt[$slot] = $now;
        return true;
    }

    /** How many replacements the slot has used in the current period. */
    public function used(int $slot) : int{
        return $this->used[$slot] ?? 0;
    }
}
