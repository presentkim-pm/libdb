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

/**
 * Keeps one problem from filling the log: a message that was logged is not logged again for a while, and the next
 * log line says how many times it happened in between. A database that is down fails every second, which would
 * otherwise write a stack trace every second.
 *
 * @internal
 */
final class LogThrottle{
    /** The most distinct messages that are remembered. */
    private const int MAX_KEYS = 100;

    /** @var array<string, array{float, int}> message => time it was last logged, repeats since */
    private array $seen = [];

    /**
     * @param Closure() : float $clock  the time in seconds
     * @param float             $window seconds to keep an identical message quiet
     */
    public function __construct(
        private readonly Closure $clock,
        private readonly float $window = 30.0
    ){}

    /**
     * Decides whether the message is logged now.
     *
     * @return string|null the text to log (the message, with the number of suppressed repeats if there were any), or
     *                     null to stay quiet
     */
    public function filter(string $message) : ?string{
        $now = ($this->clock)();
        if(isset($this->seen[$message])){
            [$last, $repeats] = $this->seen[$message];
            if($now - $last < $this->window){
                $this->seen[$message] = [$last, $repeats + 1];
                return null;
            }
            $this->seen[$message] = [$now, 0];
            return $repeats > 0 ? $message . " (repeated " . $repeats . " more times in the last " . (int) round($now - $last) . " s)" : $message;
        }
        if(count($this->seen) >= self::MAX_KEYS){
            $this->forget($now);
        }
        $this->seen[$message] = [$now, 0];
        return $message;
    }

    /** Drops the messages that are quiet again, or the oldest one if all are recent. */
    private function forget(float $now) : void{
        foreach($this->seen as $message => [$last]){
            if($now - $last >= $this->window){
                unset($this->seen[$message]);
            }
        }
        if(count($this->seen) >= self::MAX_KEYS){
            array_shift($this->seen);
        }
    }
}
