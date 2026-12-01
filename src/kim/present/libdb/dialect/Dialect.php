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

use kim\present\libdb\DialectType;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;

/**
 * Turns the schema and query objects into SQL for one database.
 * Implementations are stateless and can be shared freely.
 */
interface Dialect{
    public function getType() : DialectType;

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
     * @param list<Column<mixed>> $keys        the columns that identify the existing row
     * @param string              $assignments the compiled `column = value` list, empty if there is nothing to update
     */
    public function compileUpsertClause(array $keys, string $assignments) : string;

    /**
     * Returns the SQL for the value that an upsert tried to insert into the column.
     *
     * @param Column<mixed> $column
     */
    public function compileExcluded(Column $column) : string;

    /** Returns the clause that locks the selected rows until the end of the transaction, or "" if unsupported. */
    public function compileForUpdate() : string;
}
