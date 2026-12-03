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
 * Stores the backing value of a backed enum: VARCHAR(64) for string enums, an integer for int enums.
 *
 * @template E of \BackedEnum
 * @implements ColumnType<E>
 *
 * @internal
 */
final class EnumType implements ColumnType{
    private readonly bool $intBacked;

    /** @param class-string<E> $class */
    public function __construct(private readonly string $class){
        $backingType = (new \ReflectionEnum($class))->getBackingType();
        $this->intBacked = $backingType?->getName() === "int";
    }

    public function getSqlType(Dialect $dialect) : string{
        return match(true){
            $this->intBacked => (new IntegerType())->getSqlType($dialect),
            $dialect->getType() === DialectType::MYSQL => "VARCHAR(64)",
            default => "TEXT"
        };
    }

    public function getPhpType() : string{
        return $this->class;
    }

    public function isNullable() : bool{
        return false;
    }

    public function toDatabase(mixed $value) : int|string{
        return $value instanceof $this->class
            ? $value->value
            : throw new \TypeError("Expected " . $this->class . ", got " . get_debug_type($value));
    }

    public function fromDatabase(int|float|string|null $value) : \BackedEnum{
        if($value === null){
            throw new \UnexpectedValueException("Cannot convert null to " . $this->class);
        }
        $class = $this->class;
        $key = $this->intBacked ? (new IntegerType())->fromDatabase($value) : (string) $value;
        return $class::tryFrom($key)
            ?? throw new \UnexpectedValueException("Invalid value for " . $class . ": " . $key);
    }
}
