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
 * A long text column (TEXT) or a binary column (BLOB, LONGBLOB on MySQL).
 *
 * @implements ColumnType<string>
 *
 * @internal
 */
final class TextType implements ColumnType{
    /** @param bool $binary whether the column holds binary data */
    public function __construct(private readonly bool $binary = false){}

    public function getSqlType(Dialect $dialect) : string{
        return match(true){
            !$this->binary => "TEXT",
            $dialect->getType() === DialectType::MYSQL => "LONGBLOB",
            default => "BLOB"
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
