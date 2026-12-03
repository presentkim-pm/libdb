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

namespace kim\present\libdb\query;

use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\Op;
use kim\present\libdb\expr\ParamBag;

/**
 * The WHERE clause shared by queries that filter rows.
 *
 * @internal
 */
trait WhereTrait{
    /** @var Expression<bool>|null */
    private ?Expression $where = null;

    /**
     * Only keeps the rows for which the condition is true. Calling it again adds a condition that must hold too.
     *
     * @param Expression<bool> $condition built with the columns of the table, such as `$users->coins->gt(100)`; combine
     *                                    several with {@link \kim\present\libdb\expr\Op::and()} and `Op::or()`
     * @return $this
     */
    public function where(Expression $condition) : static{
        $this->where = $this->where === null ? $condition : Op::and($this->where, $condition);
        return $this;
    }

    /** Returns ` WHERE ...`, or "" if there is no condition. */
    private function compileWhere(Dialect $dialect, ParamBag $params) : string{
        return $this->where === null ? "" : " WHERE " . $this->where->compile($dialect, $params);
    }
}
