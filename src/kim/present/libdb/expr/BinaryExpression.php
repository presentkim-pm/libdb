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
use kim\present\libdb\schema\type\ColumnType;

/**
 * `(left OP right)` for comparisons, arithmetic and LIKE.
 *
 * @template-covariant T
 * @extends Expression<T>
 *
 * @internal
 */
final class BinaryExpression extends Expression{
    /**
     * @param Expression<mixed>  $left
     * @param Expression<mixed>  $right
     * @param ColumnType<T>|null $type  type of the result
     */
    public function __construct(
        private readonly string $operator,
        private readonly Expression $left,
        private readonly Expression $right,
        private readonly ?ColumnType $type
    ){}

    public function compile(Dialect $dialect, ParamBag $params) : string{
        $left = $this->left->compile($dialect, $params);
        $right = $this->right->compile($dialect, $params);
        return "(" . $left . " " . $this->operator . " " . $right . ")";
    }

    public function getValueType() : ?ColumnType{
        return $this->type;
    }
}
