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

use InvalidArgumentException;

/**
 * Converts a PHP value for binding and names the column in the error when the value has the wrong type.
 *
 * @internal
 */
final class ValueCheck{
    private function __construct(){}

    /**
     * Converts the value with the type, as {@link ColumnType::toDatabase()} does.
     *
     * @param ColumnType<mixed> $type
     * @param string            $what what the value is for, such as `users.coins`
     *
     * @throws InvalidArgumentException if the value does not have the PHP type of the column
     */
    public static function toDatabase(ColumnType $type, mixed $value, string $what) : int|float|string|null{
        try{
            return $type->toDatabase($value);
        }catch(\TypeError $e){
            throw new InvalidArgumentException(
                $what . " expects " . $type->getPhpType() . ", " . get_debug_type($value) . " given",
                0,
                $e
            );
        }
    }
}
