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
use kim\present\libdb\schema\type\MixedType;
use kim\present\libdb\schema\type\ValueCheck;

/**
 * A value bound as a query parameter.
 *
 * @template-covariant T
 * @extends Expression<T>
 *
 * @internal
 */
final class Literal extends Expression{
    private int|float|string|null $converted = null;

    /**
     * @param T                  $value
     * @param ColumnType<T>|null $type  converts the value for binding; scalars, bools and enums are bound as they are when null
     */
    public function __construct(
        private readonly mixed $value,
        private readonly ?ColumnType $type = null
    ){}

    public function compile(Dialect $dialect, ParamBag $params) : string{
        return $params->add($this->converted ?? ($this->type ?? new MixedType())->toDatabase($this->value));
    }

    /**
     * Converts the value now, so that a value of the wrong type fails where it is given and not where the query runs.
     *
     * @param string $what what the value is for, such as `users.coins`
     *
     * @return $this
     * @throws \InvalidArgumentException if the value does not have the PHP type of the type
     */
    public function prepare(string $what) : self{
        if($this->type !== null){
            $this->converted = ValueCheck::toDatabase($this->type, $this->value, $what);
        }
        return $this;
    }

    public function getValueType() : ?ColumnType{
        return $this->type;
    }
}
