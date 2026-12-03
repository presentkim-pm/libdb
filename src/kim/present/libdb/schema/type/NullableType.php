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
 * Makes the wrapped type accept NULL.
 *
 * @template-covariant T
 * @implements ColumnType<T|null>
 *
 * @internal
 */
final class NullableType implements ColumnType{
    /** @param ColumnType<T> $inner */
    public function __construct(private readonly ColumnType $inner){}

    /**
     * Returns the wrapped type.
     *
     * @return ColumnType<T>
     */
    public function getInner() : ColumnType{
        return $this->inner;
    }

    public function getSqlType(Dialect $dialect) : string{
        return $this->inner->getSqlType($dialect);
    }

    public function getPhpType() : string{
        return $this->inner->getPhpType() . "|null";
    }

    public function isNullable() : bool{
        return true;
    }

    public function toDatabase(mixed $value) : int|float|string|null{
        return $value === null ? null : $this->inner->toDatabase($value);
    }

    public function fromDatabase(int|float|string|null $value) : mixed{
        return $value === null ? null : $this->inner->fromDatabase($value);
    }
}
