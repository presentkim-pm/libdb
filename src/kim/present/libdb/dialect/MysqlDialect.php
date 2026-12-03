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
 * SQL for MySQL 8 and MariaDB.
 *
 * @internal
 */
final class MysqlDialect extends AbstractDialect{
    /** SQL types that MySQL does not allow literal defaults for. */
    private const array NO_DEFAULT_TYPES = ["TEXT", "LONGTEXT", "BLOB", "LONGBLOB", "JSON"];

    public function getType() : DialectType{
        return DialectType::MYSQL;
    }

    public function getMaxParams() : int{
        return 65535;
    }

    public function quoteIdentifier(string $name) : string{
        return "`" . str_replace("`", "``", $name) . "`";
    }

    public function compileCreateTable(Table $table) : array{
        $this->assertValidKeys($table);

        $definitions = [];
        foreach($table->getColumns() as $column){
            $sqlType = $column->getType()->getSqlType($this);
            if($column->hasDefault() && in_array($sqlType, self::NO_DEFAULT_TYPES, true)){
                throw new \LogicException(
                    "MySQL does not allow a default value for the " . $sqlType . " column " . $table->getName() . "." . $column->getName()
                );
            }
            $definition = $this->compileColumnBase($column);
            if($column->isAutoIncrement()){
                $definition .= " AUTO_INCREMENT";
            }
            if($column->isUnique()){
                $definition .= " UNIQUE";
            }
            $definitions[] = $definition;
        }
        $primaryKey = $table->getPrimaryKey();
        if($primaryKey !== []){
            $definitions[] = "PRIMARY KEY " . $this->compileNameList(array_map(
                static fn(Column $column) : string => $column->getName(),
                $primaryKey
            ));
        }
        foreach($table->getIndexes() as $index){
            $definitions[] = ($index->unique ? "UNIQUE INDEX " : "INDEX ") . $this->quoteIdentifier($index->name)
                . " " . $this->compileNameList($index->columns);
        }
        array_push($definitions, ...$this->compileForeignKeys($table));

        return [
            "CREATE TABLE IF NOT EXISTS " . $this->quoteIdentifier($table->getName())
            . " (" . implode(", ", $definitions) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
    }

    protected function compileCollation(Column $column, string $sqlType) : string{
        if(!str_starts_with($sqlType, "VARCHAR") && !str_ends_with($sqlType, "TEXT")){
            return "";
        }
        //the server default (utf8mb4_0900_ai_ci) ignores case and accents: pin the same case-sensitive behaviour
        //that SQLite has
        return $column->isCaseInsensitive() ? " COLLATE utf8mb4_unicode_ci" : " COLLATE utf8mb4_bin";
    }

    public function compileTableColumnsQuery(string $table) : CompiledQuery{
        return new CompiledQuery(
            "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION",
            [$table],
            QueryMode::SELECT
        );
    }

    public function compileInsertPrefix(bool $orIgnore) : string{
        return $orIgnore ? "INSERT IGNORE INTO" : "INSERT INTO";
    }

    public function compileEmptyInsertValues() : string{
        return "() VALUES ()";
    }

    public function compileUpsertClause(array $keys, string $assignments) : string{
        if($assignments === ""){
            // MySQL has no DO NOTHING: assigning a key column to itself leaves the existing row untouched
            $name = $this->quoteIdentifier($keys[0]->getName());
            $assignments = $name . " = " . $name;
        }
        return " ON DUPLICATE KEY UPDATE " . $assignments;
    }

    public function compileExcluded(Column $column) : string{
        return "VALUES(" . $this->quoteIdentifier($column->getName()) . ")";
    }

    public function compileForUpdate() : string{
        return " FOR UPDATE";
    }

    protected function quoteString(string $value) : string{
        return "'" . str_replace(["\\", "'"], ["\\\\", "''"], $value) . "'";
    }
}
