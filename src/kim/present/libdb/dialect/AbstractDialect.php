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

use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;

/**
 * The parts of CREATE TABLE compilation that SQLite and MySQL share.
 *
 * @internal
 */
abstract class AbstractDialect implements Dialect{
    /** Most parameters that libdb binds in one statement of its own, whatever the database accepts. */
    private const int BATCH_PARAMS = 30000;

    public function getBatchParams() : int{
        return min(self::BATCH_PARAMS, $this->getMaxParams());
    }

    /**
     * Returns the SQL literal for a default value.
     */
    protected function compileLiteral(int|float|string|null $value) : string{
        return match(true){
            $value === null => "NULL",
            is_string($value) => $this->quoteString($value),
            default => (string) $value
        };
    }

    /** Quotes a string as an SQL string literal. */
    protected function quoteString(string $value) : string{
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function compileAddColumn(Table $table, Column $column) : string{
        return "ALTER TABLE " . $this->quoteIdentifier($table->getName()) . " ADD COLUMN " . $this->compileColumnBase($column);
    }

    /**
     * Returns `NAME TYPE [NOT NULL] [DEFAULT x]`, the part of a column definition that does not depend on keys.
     *
     * @param Column<covariant mixed> $column
     */
    protected function compileColumnBase(Column $column) : string{
        $sqlType = $column->getType()->getSqlType($this);
        $sql = $this->quoteIdentifier($column->getName()) . " " . $sqlType . $this->compileCollation($column, $sqlType);
        if(!$column->getType()->isNullable()){
            $sql .= " NOT NULL";
        }
        if($column->hasDefault()){
            $sql .= " DEFAULT " . $this->compileLiteral($column->getDefault());
        }
        return $sql;
    }

    /**
     * Returns the ` COLLATE x` clause of a text column, or "" if the column is not text or keeps the default.
     *
     * @param Column<covariant mixed> $column
     */
    abstract protected function compileCollation(Column $column, string $sqlType) : string;

    /**
     * Returns `("a", "b")`.
     *
     * @param list<string> $names
     */
    protected function compileNameList(array $names) : string{
        return "(" . implode(", ", array_map($this->quoteIdentifier(...), $names)) . ")";
    }

    /**
     * Returns the table level constraints shared by every dialect: foreign keys.
     *
     * @return list<string>
     */
    protected function compileForeignKeys(Table $table) : array{
        $sql = [];
        foreach($table->getForeignKeys() as $key){
            $sql[] = "FOREIGN KEY " . $this->compileNameList([$key->column->getName()])
                . " REFERENCES " . $this->quoteIdentifier($key->target->getTable()->getName())
                . " " . $this->compileNameList([$key->target->getName()])
                . " ON DELETE " . $key->onDelete->toSql();
        }
        return $sql;
    }

    /**
     * Throws if the key definitions of the table cannot be expressed.
     *
     * @throws \LogicException
     */
    protected function assertValidKeys(Table $table) : void{
        $primaryKey = $table->getPrimaryKey();
        foreach($table->getColumns() as $column){
            if(!$column->isAutoIncrement()){
                continue;
            }
            if(count($primaryKey) !== 1 || $primaryKey[0] !== $column){
                throw new \LogicException(
                    "Auto increment column " . $table->getName() . "." . $column->getName() . " must be the only primary key column"
                );
            }
        }
    }
}
