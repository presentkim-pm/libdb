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

use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\schema\type\BoolType;
use kim\present\libdb\schema\type\ColumnType;

/**
 * `(NOT value)`
 *
 * @extends Expression<bool>
 *
 * @internal
 */
final class NotExpression extends Expression{
    /** @param Expression<bool> $value */
    public function __construct(private readonly Expression $value){}

    public function compile(Dialect $dialect, ParamBag $params) : string{
        return "(NOT " . $this->value->compile($dialect, $params) . ")";
    }

    public function getValueType() : ColumnType{
        return new BoolType();
    }
}
