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
 * @implements ColumnType<int>
 *
 * @internal
 */
final class IntegerType implements ColumnType{
    /** @param bool $big whether the column is 64-bit (BIGINT on MySQL) */
    public function __construct(private readonly bool $big = false){}

    public function getSqlType(Dialect $dialect) : string{
        return match($dialect->getType()){
            DialectType::SQLITE => "INTEGER",
            DialectType::MYSQL => $this->big ? "BIGINT" : "INT"
        };
    }

    public function getPhpType() : string{
        return "int";
    }

    public function isNullable() : bool{
        return false;
    }

    public function toDatabase(mixed $value) : int{
        return $value;
    }

    public function fromDatabase(int|float|string|null $value) : int{
        return match(true){
            is_int($value) => $value,
            is_float($value) => (int) $value,
            is_string($value) && is_numeric($value) => (int) $value,
            default => throw new \UnexpectedValueException("Cannot convert " . get_debug_type($value) . " to int")
        };
    }
}
