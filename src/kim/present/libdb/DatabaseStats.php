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

/**
 * A snapshot of what a {@link Database} is doing, from {@link Database::getStats()}. Meant for a status command, a
 * metrics exporter or a log line when the server lags.
 */
final readonly class DatabaseStats{
    /**
     * @param int       $queuedQueries    queries that wait in the server for a free connection
     * @param int       $inFlightQueries  queries that were sent to a worker and have not answered yet
     * @param list<int> $workerLoad       queries in flight, for each worker (connection)
     * @param int       $dirtyEntities    loaded entities with changes that are not written yet
     * @param int       $pendingEntities  new entities that are not inserted yet
     * @param int       $stuckEntities    always 0: a rejected UPDATE is reverted instead of staying unsaved. Kept so that
     *                                    code that reads it keeps working
     * @param int       $queriesRun       queries that finished (successfully or not) since the database opened
     * @param int       $queriesFailed    queries that finished with an error
     * @param int       $flushCount       entity flushes since the database opened
     * @param float     $averageFlushMs   the average time of a flush, in milliseconds
     * @param string|null $lastError      the last failure, as `ClassName: message`, null if there was none
     * @param float|null  $lastErrorAt    when it happened, as a unix timestamp
     */
    public function __construct(
        public int $queuedQueries,
        public int $inFlightQueries,
        public array $workerLoad,
        public int $dirtyEntities,
        public int $pendingEntities,
        public int $stuckEntities,
        public int $queriesRun,
        public int $queriesFailed,
        public int $flushCount,
        public float $averageFlushMs,
        public ?string $lastError,
        public ?float $lastErrorAt
    ){}
}
