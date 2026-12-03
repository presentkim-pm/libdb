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
 * A string column with a maximum length (VARCHAR, TEXT on SQLite).
 *
 * @implements ColumnType<string>
 *
 * @internal
 */
final class StringType implements ColumnType{
    public function __construct(private readonly int $length){
        if($length < 1){
            throw new \InvalidArgumentException("Length must be positive, got $length");
        }
    }

    public function getSqlType(Dialect $dialect) : string{
        return match($dialect->getType()){
            DialectType::SQLITE => "TEXT",
            DialectType::MYSQL => "VARCHAR(" . $this->length . ")"
        };
    }

    public function getPhpType() : string{
        return "string";
    }

    public function isNullable() : bool{
        return false;
    }

    public function toDatabase(mixed $value) : string{
        return $value;
    }

    public function fromDatabase(int|float|string|null $value) : string{
        return $value === null ? throw new \UnexpectedValueException("Cannot convert null to string") : (string) $value;
    }
}
