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
 * `(value IN (a, b, ...))`. An empty list compiles to a constant: false for IN, true for NOT IN.
 *
 * @extends Expression<bool>
 *
 * @internal
 */
final class InListExpression extends Expression{
    /**
     * @param Expression<mixed>       $value
     * @param list<Expression<mixed>> $items
     */
    public function __construct(
        private readonly Expression $value,
        private readonly array $items,
        private readonly bool $negated
    ){}

    public function compile(Dialect $dialect, ParamBag $params) : string{
        if($this->items === []){
            return $this->negated ? "(1 = 1)" : "(1 = 0)";
        }
        $value = $this->value->compile($dialect, $params);
        $items = [];
        foreach($this->items as $item){
            $items[] = $item->compile($dialect, $params);
        }
        return "(" . $value . ($this->negated ? " NOT IN (" : " IN (") . implode(", ", $items) . "))";
    }

    public function getValueType() : ColumnType{
        return new BoolType();
    }
}
