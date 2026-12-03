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

namespace kim\present\libdb\expr;

/**
 * An expression with a sort direction, used by ORDER BY. Build it with `$column->asc()` or `$column->desc()` and pass
 * it to `orderBy()` of a query. It only holds the two values, nothing is compiled or validated here.
 */
final readonly class OrderBy{
    /**
     * @param Expression<mixed> $expression the value to sort by: a column, an aggregate, any expression
     * @param bool              $descending true for DESC, false for ASC
     */
    public function __construct(
        public Expression $expression,
        public bool $descending = false
    ){}
}
