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

/**
 * A type for values without a schema, such as raw SQL expressions. Values read from the database pass through unchanged.
 *
 * @implements ColumnType<mixed>
 *
 * @internal
 */
final class MixedType implements ColumnType{
    public function getSqlType(Dialect $dialect) : string{
        throw new \LogicException("MixedType cannot be used as a column type");
    }

    public function getPhpType() : string{
        return "mixed";
    }

    public function isNullable() : bool{
        return true;
    }

    public function toDatabase(mixed $value) : int|float|string|null{
        return match(true){
            $value === null, is_int($value), is_float($value), is_string($value) => $value,
            is_bool($value) => $value ? 1 : 0,
            $value instanceof \BackedEnum => $value->value,
            default => throw new \InvalidArgumentException("Cannot bind a value of type " . get_debug_type($value))
        };
    }

    public function fromDatabase(int|float|string|null $value) : mixed{
        return $value;
    }
}
