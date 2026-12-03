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
 * Converts between PHP values and the values stored in a column.
 *
 * @template-covariant T
 *
 * @internal
 */
interface ColumnType{
    /** Returns the SQL type to use in CREATE TABLE for the dialect. */
    public function getSqlType(Dialect $dialect) : string;

    /** Returns the PHP type that values of this type have, for error messages: `int`, `string`, `array`, a class name. */
    public function getPhpType() : string;

    /** Returns true if the column accepts NULL. */
    public function isNullable() : bool;

    /**
     * Converts a PHP value into a value that can be bound as a query parameter.
     *
     * @template V of T
     * @param V $value
     */
    public function toDatabase(mixed $value) : int|float|string|null;

    /**
     * Converts a value returned by the database into a PHP value. Drivers may return numbers as strings,
     * so implementations accept every reasonable representation of the stored value.
     *
     * @return T
     * @throws \UnexpectedValueException if the value cannot be converted
     */
    public function fromDatabase(int|float|string|null $value) : mixed;
}
