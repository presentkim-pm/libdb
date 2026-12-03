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

namespace kim\present\libdb\entity;

use DateTimeImmutable;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\DialectType;
use kim\present\libdb\schema\type\ColumnType;
use UnexpectedValueException;

/**
 * A point in time stored as a BIGINT of unix milliseconds, so that it means the same on both dialects whatever the
 * time zone of the server is. The value comes back in UTC.
 *
 * @implements ColumnType<DateTimeImmutable>
 *
 * @internal
 */
final class DateTimeType implements ColumnType{
    public function getSqlType(Dialect $dialect) : string{
        return match($dialect->getType()){
            DialectType::SQLITE => "INTEGER",
            DialectType::MYSQL => "BIGINT"
        };
    }

    public function getPhpType() : string{
        return DateTimeImmutable::class;
    }

    public function isNullable() : bool{
        return false;
    }

    public function toDatabase(mixed $value) : int{
        if(!$value instanceof DateTimeImmutable){
            throw new \TypeError("Expected a DateTimeImmutable, got " . get_debug_type($value));
        }
        return $value->getTimestamp() * 1000 + intdiv((int) $value->format("u"), 1000);
    }

    public function fromDatabase(int|float|string|null $value) : DateTimeImmutable{
        if(is_string($value) && is_numeric($value)){
            $value = (float) $value;
        }
        if(!is_int($value) && !is_float($value)){
            throw new UnexpectedValueException("Cannot convert " . get_debug_type($value) . " to DateTimeImmutable");
        }
        $milliseconds = (int) $value;
        $seconds = intdiv($milliseconds, 1000);
        $rest = $milliseconds - $seconds * 1000;
        if($rest < 0){
            $rest += 1000;
            --$seconds;
        }
        $time = DateTimeImmutable::createFromFormat("U.u", sprintf("%d.%06d", $seconds, $rest * 1000));
        return $time === false ? throw new UnexpectedValueException("Invalid time " . $milliseconds) : $time;
    }
}
