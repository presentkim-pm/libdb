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

namespace kim\present\libdb\schema\type;

use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\DialectType;

/**
 * @implements ColumnType<float>
 *
 * @internal
 */
final class FloatType implements ColumnType{
    /** @param bool $double whether the column has double precision (DOUBLE on MySQL, FLOAT otherwise) */
    public function __construct(private readonly bool $double = false){}

    public function getSqlType(Dialect $dialect) : string{
        return match($dialect->getType()){
            DialectType::SQLITE => "REAL",
            DialectType::MYSQL => $this->double ? "DOUBLE" : "FLOAT"
        };
    }

    public function getPhpType() : string{
        return "float";
    }

    public function isNullable() : bool{
        return false;
    }

    public function toDatabase(mixed $value) : float{
        return $value;
    }

    public function fromDatabase(int|float|string|null $value) : float{
        return match(true){
            is_int($value), is_float($value) => (float) $value,
            is_string($value) && is_numeric($value) => (float) $value,
            default => throw new \UnexpectedValueException("Cannot convert " . get_debug_type($value) . " to float")
        };
    }
}
