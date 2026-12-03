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
 * @implements ColumnType<array<mixed>>
 *
 * @internal
 */
final class JsonType implements ColumnType{
    public function getSqlType(Dialect $dialect) : string{
        return match($dialect->getType()){
            DialectType::SQLITE => "TEXT",
            DialectType::MYSQL => "JSON"
        };
    }

    public function getPhpType() : string{
        return "array";
    }

    public function isNullable() : bool{
        return false;
    }

    public function toDatabase(mixed $value) : string{
        return is_array($value)
            ? json_encode($value, JSON_THROW_ON_ERROR)
            : throw new \TypeError("Expected an array, got " . get_debug_type($value));
    }

    public function fromDatabase(int|float|string|null $value) : array{
        if($value === null){
            throw new \UnexpectedValueException("Cannot convert null to array");
        }
        try{
            $decoded = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
        }catch(\JsonException $e){
            throw new \UnexpectedValueException("Invalid JSON: " . $e->getMessage(), 0, $e);
        }
        return is_array($decoded) ? $decoded : throw new \UnexpectedValueException("JSON value is not an array or object");
    }
}
