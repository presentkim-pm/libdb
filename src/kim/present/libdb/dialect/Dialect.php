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
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;

/**
 * Turns the schema and query objects into SQL for one database.
 * Implementations are stateless and can be shared freely.
 *
 * @internal
 */
interface Dialect{
    public function getType() : DialectType;

    /**
     * The most parameters (`?`) that the database accepts in one statement: 65535 on MySQL, 32766 on SQLite 3.32 and
     * newer, 999 on older SQLite.
     */
    public function getMaxParams() : int;

    /**
     * The most parameters that libdb binds in one statement of its own (multi-row INSERT, grouped UPDATE, lookup of
     * several ids): {@link getMaxParams()}, but at most 30000.
     */
    public function getBatchParams() : int;

    /** Quotes a table, column or index name for use in SQL. */
    public function quoteIdentifier(string $name) : string;

    /**
     * Returns the statements that create the table and its indexes if they do not exist yet.
     *
     * @return list<string>
     */
    public function compileCreateTable(Table $table) : array;

    /**
     * Returns the start of an INSERT statement up to, and excluding, the table name.
     *
     * @param bool $orIgnore whether rows that violate a unique constraint are skipped instead of failing
     */
    public function compileInsertPrefix(bool $orIgnore) : string;

    /** Returns the part that follows the table name of an INSERT that sets no column. */
    public function compileEmptyInsertValues() : string;

    /**
     * Returns the clause appended to an INSERT to update the existing row when a key already exists.
     *
     * @param list<Column<covariant mixed>> $keys        the columns that identify the existing row
     * @param string              $assignments the compiled `column = value` list, empty if there is nothing to update
     */
    public function compileUpsertClause(array $keys, string $assignments) : string;

    /**
     * Returns the SQL for the value that an upsert tried to insert into the column.
     *
     * @param Column<covariant mixed> $column
     */
    public function compileExcluded(Column $column) : string;

    /** Returns the clause that locks the selected rows until the end of the transaction, or "" if unsupported. */
    public function compileForUpdate() : string;

    /**
     * Returns the query that lists the columns of the table as it exists in the database (the current schema on
     * MySQL), one row per column in table order with the column name under the key `name`. No rows if the table does
     * not exist.
     */
    public function compileTableColumnsQuery(string $table) : CompiledQuery;

    /**
     * Returns the statement that adds the column to the existing table.
     *
     * @param Column<covariant mixed> $column
     */
    public function compileAddColumn(Table $table, Column $column) : string;
}
