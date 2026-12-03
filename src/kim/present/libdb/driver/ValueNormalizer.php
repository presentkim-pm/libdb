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

namespace kim\present\libdb\driver;

/**
 * Brings the values returned by database extensions to the types a QueryResult may hold.
 *
 * @internal
 */
final class ValueNormalizer{
    private function __construct(){}

    /** Returns the value as int, float, string or null. */
    public static function normalize(mixed $value) : int|float|string|null{
        return match(true){
            $value === null, is_int($value), is_float($value), is_string($value) => $value,
            is_bool($value) => $value ? 1 : 0,
            default => throw new \UnexpectedValueException("Unsupported value of type " . get_debug_type($value))
        };
    }

    /**
     * Normalizes every value of the row.
     *
     * @param array<mixed> $row
     *
     * @return array<string, int|float|string|null>
     */
    public static function normalizeRow(array $row) : array{
        $result = [];
        foreach($row as $key => $value){
            $result[(string) $key] = self::normalize($value);
        }
        return $result;
    }
}
