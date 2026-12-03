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

namespace kim\present\libdb;

/**
 * Thrown when the columns of an existing table do not match the definition in code, or when a missing column cannot
 * be added to a table that already holds rows.
 */
final class SchemaMismatchException extends DatabaseException{
    /**
     * @param list<string> $missing columns that the definition has and the table lacks
     * @param list<string> $extra   columns that the table has and the definition lacks
     */
    public function __construct(
        private readonly string $table,
        private readonly array $missing,
        private readonly array $extra,
        string $hint = "",
        ?\Throwable $previous = null
    ){
        $parts = [];
        if($missing !== []){
            $parts[] = "missing column" . (count($missing) > 1 ? "s" : "") . " " . implode(", ", $missing);
        }
        if($extra !== []){
            $parts[] = "unknown column" . (count($extra) > 1 ? "s" : "") . " " . implode(", ", $extra);
        }
        parent::__construct(
            "The table " . $table . " does not match its definition (" . implode("; ", $parts) . ")"
            . ($hint === "" ? "" : ". " . $hint),
            $previous
        );
    }

    /** Returns the name of the table that does not match. */
    public function getTable() : string{
        return $this->table;
    }

    /**
     * Columns that the definition has and the table lacks.
     *
     * @return list<string>
     */
    public function getMissingColumns() : array{
        return $this->missing;
    }

    /**
     * Columns that the table has and the definition lacks.
     *
     * @return list<string>
     */
    public function getExtraColumns() : array{
        return $this->extra;
    }
}
