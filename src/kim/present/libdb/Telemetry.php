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

namespace kim\present\libdb;

use Closure;
use kim\present\libdb\thread\LogThrottle;
use Throwable;

/**
 * Collects what {@link DatabaseStats} reports and calls the hooks of {@link Database::onSlowQuery()} and
 * {@link Database::onError()}.
 *
 * @internal
 */
final class Telemetry{
    private int $queriesRun = 0;
    private int $queriesFailed = 0;
    private int $flushCount = 0;
    private float $flushMs = 0.0;
    private ?string $lastError = null;
    private ?float $lastErrorAt = null;
    private float $slowThresholdMs = 0.0;
    /** @var (Closure(string, float) : void)|null */
    private ?Closure $slowHandler = null;
    /** @var list<Closure(DatabaseException) : void> */
    private array $errorHandlers = [];

    /**
     * @param (Closure(string, ?Throwable) : void)|null $warn  writes a warning, and the error with its stack trace if
     *                                                         there is one; null to stay silent
     * @param (Closure(string) : void)|null             $debug writes a line of the query log
     * @param Closure() : float                         $clock the unix time in seconds
     * @param bool                                      $debugLog whether to log every query with its time
     */
    public function __construct(
        private readonly ?Closure $warn,
        private readonly ?Closure $debug,
        private readonly Closure $clock,
        private readonly LogThrottle $throttle,
        private readonly bool $debugLog = false
    ){}

    /**
     * Writes a warning, unless the same one was written in the last 30 seconds.
     */
    public function warn(string $message, ?Throwable $error = null) : void{
        $text = $this->throttle->filter($message);
        if($text !== null && $this->warn !== null){
            ($this->warn)($text, $error);
        }
    }

    /**
     * Calls the handler for every query that takes at least that long, measured from the moment it was sent until its
     * answer was read on the server thread (so it includes the wait for a free connection).
     *
     * @param Closure(string, float) : void $handler receives the SQL and the milliseconds
     */
    public function setSlowQueryHandler(float $thresholdMs, Closure $handler) : void{
        $this->slowThresholdMs = $thresholdMs;
        $this->slowHandler = $handler;
    }

    /** @param Closure(DatabaseException) : void $handler */
    public function addErrorHandler(Closure $handler) : void{
        $this->errorHandlers[] = $handler;
    }

    /** Notes that a query finished. */
    public function queryFinished(string $sql, float $ms, ?DatabaseException $error) : void{
        ++$this->queriesRun;
        if($error !== null){
            ++$this->queriesFailed;
            $this->noteError($error);
        }
        if($this->debugLog && $this->debug !== null){
            ($this->debug)("[libdb] " . number_format($ms, 2) . " ms" . ($error === null ? "" : " FAILED") . ": " . self::shorten($sql));
        }
        if($this->slowHandler !== null && $ms >= $this->slowThresholdMs){
            try{
                ($this->slowHandler)($sql, $ms);
            }catch(Throwable $e){
                $this->logFailure($e);
            }
        }
    }

    /** Notes that an entity flush took that long. */
    public function flushFinished(float $ms) : void{
        ++$this->flushCount;
        $this->flushMs += $ms;
    }

    /**
     * Reports a failure that nobody awaits (the flush of a tick, an unawaited flush): logs it, at most once per 30
     * seconds for the same message, and gives it to the handlers of {@link Database::onError()}.
     */
    public function reportError(Throwable $error) : void{
        $this->noteError($error);
        $this->logFailure($error);
        if($error instanceof DatabaseException){
            foreach($this->errorHandlers as $handler){
                try{
                    $handler($error);
                }catch(Throwable $e){
                    $this->logFailure($e);
                }
            }
        }
    }

    /**
     * Returns the part of the stats that is not about the queues and entities.
     *
     * @return array{int, int, int, float, ?string, ?float} queries run, queries failed, flush count, average flush ms,
     *                                                       last error, time of the last error
     */
    public function snapshot() : array{
        return [
            $this->queriesRun,
            $this->queriesFailed,
            $this->flushCount,
            $this->flushCount === 0 ? 0.0 : $this->flushMs / $this->flushCount,
            $this->lastError,
            $this->lastErrorAt
        ];
    }

    private function noteError(Throwable $error) : void{
        $this->lastError = $error::class . ": " . $error->getMessage();
        $this->lastErrorAt = ($this->clock)();
    }

    private function logFailure(Throwable $error) : void{
        $this->warn($error::class . ": " . $error->getMessage(), $error);
    }

    private static function shorten(string $sql) : string{
        $line = trim(preg_replace("/\\s+/", " ", $sql) ?? $sql);
        return mb_strlen($line) > 200 ? mb_substr($line, 0, 197) . "..." : $line;
    }
}
