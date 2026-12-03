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
 * `(left LIKE pattern ESCAPE ?)`. The escape character is bound as a parameter, because a quoted `'\'` is not
 * portable (MySQL reads the backslash as an escape inside the quotes).
 *
 * @extends Expression<bool>
 *
 * @internal
 */
final class LikeExpression extends Expression{
    /**
     * @param Expression<mixed> $left
     * @param Expression<mixed> $pattern
     */
    public function __construct(
        private readonly Expression $left,
        private readonly Expression $pattern,
        private readonly string $escape
    ){}

    public function compile(Dialect $dialect, ParamBag $params) : string{
        $left = $this->left->compile($dialect, $params);
        $pattern = $this->pattern->compile($dialect, $params);
        return "(" . $left . " LIKE " . $pattern . " ESCAPE " . $params->add($this->escape) . ")";
    }

    public function getValueType() : ColumnType{
        return new BoolType();
    }
}
