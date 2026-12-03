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
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\QueryResult;
use Throwable;

/**
 * One statement of a flush and what to do with its entities afterwards.
 *
 * @internal
 */
final readonly class PendingWrite{
    /**
     * @param Closure(QueryResult, FlushReport) : void             $onSuccess
     * @param Closure(WriteFailure, Throwable, FlushReport) : void $onFailure
     * @param (Closure() : list<PendingWrite>)|null               $split builds statements that do the same work in
     *                                                                   smaller pieces, tried one by one when this one
     *                                                                   is rejected for good
     */
    public function __construct(
        public CompiledQuery $query,
        public Closure $onSuccess,
        public Closure $onFailure,
        public ?Closure $split = null
    ){}
}
