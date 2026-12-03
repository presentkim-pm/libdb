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

namespace kim\present\libdb\dialect;

use kim\present\libdb\CompiledQuery;
use kim\present\libdb\DialectType;
use kim\present\libdb\QueryMode;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;

/**
 * SQL for SQLite 3.24 and newer.
 *
 * @internal
 */
final class SqliteDialect extends AbstractDialect{
    /** Parameters per statement before SQLite 3.32 (`SQLITE_MAX_VARIABLE_NUMBER` was 999). */
    public const int LEGACY_MAX_PARAMS = 999;
    /** Parameters per statement from SQLite 3.32 on. */
    public const int MAX_PARAMS = 32766;
    /** `SQLite3::version()['versionNumber']` of 3.32.0. */
    public const int VERSION_32 = 3032000;

    private readonly int $maxParams;

    /**
     * @param int|null $maxParams the parameter limit to assume, for tests; null reads the version of the SQLite
     *                            library that PHP is linked to
     */
    public function __construct(?int $maxParams = null){
        $this->maxParams = max(1, $maxParams ?? self::maxParamsOfThisLibrary());
    }

    /** The parameter limit of the SQLite library that is loaded, 999 if it cannot be told. */
    public static function maxParamsOfThisLibrary() : int{
        if(!class_exists(\SQLite3::class)){
            return self::LEGACY_MAX_PARAMS;
        }
        return self::maxParamsOfVersion(\SQLite3::version()["versionNumber"]);
    }

    /** The default parameter limit of a SQLite version given as `3032000` for 3.32.0. */
    public static function maxParamsOfVersion(int $versionNumber) : int{
        return $versionNumber >= self::VERSION_32 ? self::MAX_PARAMS : self::LEGACY_MAX_PARAMS;
    }

    public function getMaxParams() : int{
        return $this->maxParams;
    }

    public function getType() : DialectType{
        return DialectType::SQLITE;
    }

    public function quoteIdentifier(string $name) : string{
        return "\"" . str_replace("\"", "\"\"", $name) . "\"";
    }

    public function compileCreateTable(Table $table) : array{
        $this->assertValidKeys($table);
        $primaryKey = $table->getPrimaryKey();

        $definitions = [];
        foreach($table->getColumns() as $column){
            if($column->isAutoIncrement()){
                // SQLite only auto increments a column declared exactly as INTEGER PRIMARY KEY AUTOINCREMENT
                $definitions[] = $this->quoteIdentifier($column->getName()) . " INTEGER PRIMARY KEY AUTOINCREMENT";
                continue;
            }
            $definition = $this->compileColumnBase($column);
            if($column->isUnique()){
                $definition .= " UNIQUE";
            }
            $definitions[] = $definition;
        }
        if($primaryKey !== [] && !$primaryKey[0]->isAutoIncrement()){
            $definitions[] = "PRIMARY KEY " . $this->compileNameList(array_map(
                static fn(Column $column) : string => $column->getName(),
                $primaryKey
            ));
        }
        array_push($definitions, ...$this->compileForeignKeys($table));

        $statements = [
            "CREATE TABLE IF NOT EXISTS " . $this->quoteIdentifier($table->getName())
            . " (" . implode(", ", $definitions) . ")"
        ];
        foreach($table->getIndexes() as $index){
            $statements[] = "CREATE " . ($index->unique ? "UNIQUE " : "") . "INDEX IF NOT EXISTS "
                . $this->quoteIdentifier($index->name) . " ON " . $this->quoteIdentifier($table->getName())
                . " " . $this->compileNameList($index->columns);
        }
        return $statements;
    }

    protected function compileCollation(Column $column, string $sqlType) : string{
        //the default collation of SQLite is BINARY, which is the case-sensitive behaviour that libdb wants
        return $column->isCaseInsensitive() && $sqlType === "TEXT" ? " COLLATE NOCASE" : "";
    }

    public function compileTableColumnsQuery(string $table) : CompiledQuery{
        return new CompiledQuery("PRAGMA table_info(" . $this->quoteIdentifier($table) . ")", [], QueryMode::SELECT);
    }

    public function compileInsertPrefix(bool $orIgnore) : string{
        return $orIgnore ? "INSERT OR IGNORE INTO" : "INSERT INTO";
    }

    public function compileEmptyInsertValues() : string{
        return "DEFAULT VALUES";
    }

    public function compileUpsertClause(array $keys, string $assignments) : string{
        $target = $this->compileNameList(array_map(static fn(Column $column) : string => $column->getName(), $keys));
        return " ON CONFLICT" . $target . ($assignments === "" ? " DO NOTHING" : " DO UPDATE SET " . $assignments);
    }

    public function compileExcluded(Column $column) : string{
        return "excluded." . $this->quoteIdentifier($column->getName());
    }

    public function compileForUpdate() : string{
        return "";
    }
}
