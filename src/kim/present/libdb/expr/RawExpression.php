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
 * A fragment of SQL written by hand, with `?` placeholders for its parameters.
 *
 * @template-covariant T
 * @extends Expression<T>
 */
final class RawExpression extends Expression{
    /**
     * @param list<int|float|string|bool|null> $values values bound to the `?` placeholders in $sql
     * @param ColumnType<T>|null               $type   type of the result
     */
    public function __construct(
        private readonly string $sql,
        private readonly array $values,
        private readonly ?ColumnType $type
    ){
        if(substr_count($sql, "?") !== count($values)){
            throw new \InvalidArgumentException("Raw expression has a different number of placeholders and parameters");
        }
    }

    public function compile(Dialect $dialect, ParamBag $params) : string{
        $values = $this->values;
        return preg_replace_callback(
            "/\?/",
            static fn() : string => $params->add(array_shift($values)),
            $this->sql
        ) ?? throw new \LogicException("Failed to compile raw expression");
    }

    public function getValueType() : ?ColumnType{
        return $this->type;
    }
}
