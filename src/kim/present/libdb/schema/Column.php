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

namespace kim\present\libdb\schema;

use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\expr\Expression;
use kim\present\libdb\expr\ParamBag;
use kim\present\libdb\schema\type\ColumnType;
use kim\present\libdb\schema\type\NullableType;
use kim\present\libdb\schema\type\ValueCheck;

/**
 * A column of a table. It is both the schema of the column and an expression that refers to it in queries.
 * Columns are created by the factories of {@link Table}, which also register them.
 *
 * @template T
 * @extends Expression<T>
 */
final class Column extends Expression{
    private bool $primaryKey = false;
    private bool $autoIncrement = false;
    private bool $unique = false;
    private bool $caseInsensitive = false;
    private bool $hasDefault = false;
    private int|float|string|null $default = null;
    /** @var Column<covariant mixed>|null */
    private ?Column $reference = null;
    private ReferenceOption $onDelete = ReferenceOption::RESTRICT;

    /**
     * @internal use the column factories of {@link Table}
     *
     * @param ColumnType<T> $type
     */
    public function __construct(
        private readonly Table $table,
        private readonly string $name,
        private readonly ColumnType $type
    ){}

    /** Returns the table that owns the column. */
    public function getTable() : Table{
        return $this->table;
    }

    /** Returns the name of the column in the database. */
    public function getName() : string{
        return $this->name;
    }

    /**
     * @internal
     *
     * @return ColumnType<T>
     */
    public function getType() : ColumnType{
        return $this->type;
    }

    /** Whether the column is (part of) the primary key. */
    public function isPrimaryKey() : bool{
        return $this->primaryKey;
    }

    /** Whether the database assigns the values of the column. */
    public function isAutoIncrement() : bool{
        return $this->autoIncrement;
    }

    /** Whether the column has a unique constraint of its own (not counting composite unique indexes). */
    public function isUnique() : bool{
        return $this->unique;
    }

    /** Whether text comparisons, uniqueness and ordering of this column ignore case. See {@link caseInsensitive()}. */
    public function isCaseInsensitive() : bool{
        return $this->caseInsensitive;
    }

    /** Whether the column has a default value, see {@link default()}. */
    public function hasDefault() : bool{
        return $this->hasDefault;
    }

    /** Returns the default value as stored in the database. Only meaningful if {@link hasDefault()} is true. */
    public function getDefault() : int|float|string|null{
        return $this->default;
    }

    /**
     * Returns the column that this column references with a foreign key, see {@link references()}.
     *
     * @return Column<covariant mixed>|null null if the column has no foreign key
     */
    public function getReference() : ?Column{
        return $this->reference;
    }

    /** Returns what happens to a row when the row it references is deleted, see {@link references()}. */
    public function getOnDelete() : ReferenceOption{
        return $this->onDelete;
    }

    /**
     * Makes this column (part of) the primary key of the table. For a key over several columns use the `primaryKey()`
     * of the table.
     *
     * @return $this
     */
    public function primaryKey() : static{
        $this->primaryKey = true;
        return $this;
    }

    /**
     * Makes the database assign increasing values to this column when none is given. The column must be the primary key
     * and an integer; the check happens when the table is created, not here.
     *
     * @return $this
     */
    public function autoIncrement() : static{
        $this->autoIncrement = true;
        return $this;
    }

    /**
     * Forbids two rows from having the same value in this column.
     *
     * @return $this
     */
    public function unique() : static{
        $this->unique = true;
        return $this;
    }

    /**
     * Makes comparisons, uniqueness and ordering of this text column ignore case (SQLite `COLLATE NOCASE`, MySQL
     * `utf8mb4_unicode_ci`). Without it a text column is case-sensitive on both databases (SQLite's default, and
     * `utf8mb4_bin` that libdb gives MySQL columns instead of the server's case-insensitive default). Has no effect on
     * columns that are not text. `LIKE` is a separate matter: SQLite's `LIKE` ignores the case of ASCII letters
     * whatever the column says, MySQL's follows the collation.
     *
     * @return $this
     */
    public function caseInsensitive() : static{
        $this->caseInsensitive = true;
        return $this;
    }

    /**
     * Sets the value used when an insert does not give one. The value is converted the way the column stores values
     * (an enum case becomes its backing value, an array becomes JSON), and it is part of the CREATE TABLE statement, so
     * it also applies to rows that exist before a column is added with `addMissingColumns()`.
     *
     * @template V of T
     * @param V $value
     * @return $this
     * @throws \InvalidArgumentException if the value does not have the PHP type of the column
     */
    public function default(mixed $value) : static{
        $this->default = ValueCheck::toDatabase($this->type, $value, $this->describe());
        $this->hasDefault = true;
        return $this;
    }

    /**
     * Adds a foreign key to the target column. Both databases enforce it: libdb turns `foreign_keys` on for SQLite
     * connections. Create the target table first (see `createMissing()`).
     *
     * @template V of T
     * @param Column<V> $target
     * @return $this
     */
    public function references(Column $target, ReferenceOption $onDelete = ReferenceOption::RESTRICT) : static{
        $this->reference = $target;
        $this->onDelete = $onDelete;
        return $this;
    }

    /**
     * Returns a column that also accepts NULL. The new column takes the place of this one in the table, so this
     * object must not be used afterwards: assign the result to the property that held this column.
     *
     * @return Column<T|null>
     */
    public function nullable() : Column{
        $nullable = new Column($this->table, $this->name, new NullableType($this->type));
        $nullable->primaryKey = $this->primaryKey;
        $nullable->autoIncrement = $this->autoIncrement;
        $nullable->unique = $this->unique;
        $nullable->caseInsensitive = $this->caseInsensitive;
        $nullable->hasDefault = $this->hasDefault;
        $nullable->default = $this->default;
        $nullable->reference = $this->reference;
        $nullable->onDelete = $this->onDelete;
        $this->table->replaceColumn($this, $nullable);
        return $nullable;
    }

    /** @internal */
    public function compile(Dialect $dialect, ParamBag $params) : string{
        return $dialect->quoteIdentifier($this->table->getName()) . "." . $dialect->quoteIdentifier($this->name);
    }

    /** @internal */
    public function getValueType() : ColumnType{
        return $this->type;
    }

    protected function describe() : string{
        return $this->table->getName() . "." . $this->name;
    }
}
