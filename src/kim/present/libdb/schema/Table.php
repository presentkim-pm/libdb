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

use kim\present\libdb\schema\type\BoolType;
use kim\present\libdb\schema\type\ColumnType;
use kim\present\libdb\schema\type\EnumType;
use kim\present\libdb\schema\type\FloatType;
use kim\present\libdb\schema\type\IntegerType;
use kim\present\libdb\schema\type\JsonType;
use kim\present\libdb\schema\type\StringType;
use kim\present\libdb\schema\type\TextType;

/**
 * Base class of table definitions. Subclasses declare their columns as properties and create them in the constructor
 * with the column factories (`integer()`, `varchar()`, `json()`, ...); every factory registers the column, and
 * returns it so that it can be refined (`->primaryKey()`, `->unique()`, `->nullable()`). Indexes and a composite
 * primary key are declared in the constructor too.
 *
 * ```php
 * final class Users extends Table{
 *     public Column $id;
 *     public Column $name;
 *     public function __construct(){
 *         parent::__construct("users");
 *         $this->id = $this->integer("id")->primaryKey()->autoIncrement();
 *         $this->name = $this->varchar("name", 32)->unique();
 *     }
 * }
 * ```
 *
 * The factories throw a `LogicException` for a name that is used twice in one table.
 */
abstract class Table{
    /** The longest identifier that MySQL accepts. */
    private const int MAX_INDEX_NAME = 64;

    /** @var array<string, Column<covariant mixed>> columns by name, in declaration order */
    private array $columns = [];
    /** @var list<string>|null primary key columns in key order, if set explicitly */
    private ?array $primaryKeyOrder = null;
    /** @var list<Index> */
    private array $indexes = [];

    /**
     * @param string $name the name of the table in the database. It is quoted when it is used, so it may be a reserved
     *                     word
     */
    public function __construct(private readonly string $name){}

    /** Returns the name of the table in the database. */
    public function getName() : string{
        return $this->name;
    }

    /**
     * Returns the columns in declaration order.
     *
     * @return list<Column<covariant mixed>>
     */
    public function getColumns() : array{
        return array_values($this->columns);
    }

    /**
     * Returns the primary key columns in key order.
     *
     * @return list<Column<covariant mixed>>
     */
    public function getPrimaryKey() : array{
        if($this->primaryKeyOrder !== null){
            return array_map(fn(string $name) : Column => $this->columns[$name], $this->primaryKeyOrder);
        }
        return array_values(array_filter($this->columns, static fn(Column $column) : bool => $column->isPrimaryKey()));
    }

    /**
     * @internal
     *
     * @return list<Index>
     */
    public function getIndexes() : array{
        return $this->indexes;
    }

    /**
     * @internal
     *
     * @return list<ForeignKey>
     */
    public function getForeignKeys() : array{
        $keys = [];
        foreach($this->columns as $column){
            $target = $column->getReference();
            if($target !== null){
                $keys[] = new ForeignKey($column, $target, $column->getOnDelete());
            }
        }
        return $keys;
    }

    /**
     * Puts a replacement column in the place of a column of this table.
     *
     * @internal called by {@link Column::nullable()}; not for plugins
     *
     * @param Column<covariant mixed> $old
     * @param Column<covariant mixed> $new
     *
     * @throws \LogicException if the old column is not registered in this table
     */
    public function replaceColumn(Column $old, Column $new) : void{
        if(($this->columns[$old->getName()] ?? null) !== $old){
            throw new \LogicException("Column " . $old->getName() . " is not registered in table " . $this->name);
        }
        $this->columns[$old->getName()] = $new;
    }

    /**
     * Creates a column of a custom type and registers it in this table.
     *
     * @template T
     * @param ColumnType<T> $type
     * @return Column<T>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function column(string $name, ColumnType $type) : Column{
        if(isset($this->columns[$name])){
            throw new \LogicException("Table " . $this->name . " already has a column named " . $name);
        }
        $column = new Column($this, $name, $type);
        $this->columns[$name] = $column;
        return $column;
    }

    /**
     * Creates an INTEGER column (INT on MySQL).
     *
     * @return Column<int>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function integer(string $name) : Column{
        return $this->column($name, new IntegerType());
    }

    /**
     * Creates a 64-bit integer column (INTEGER on SQLite, BIGINT on MySQL).
     *
     * @return Column<int>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function long(string $name) : Column{
        return $this->column($name, new IntegerType(true));
    }

    /**
     * Creates a single precision floating point column (REAL on SQLite, FLOAT on MySQL).
     *
     * @return Column<float>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function float(string $name) : Column{
        return $this->column($name, new FloatType());
    }

    /**
     * Creates a double precision floating point column (REAL on SQLite, DOUBLE on MySQL).
     *
     * @return Column<float>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function double(string $name) : Column{
        return $this->column($name, new FloatType(true));
    }

    /**
     * Creates a boolean column (INTEGER on SQLite, TINYINT(1) on MySQL).
     *
     * @return Column<bool>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function bool(string $name) : Column{
        return $this->column($name, new BoolType());
    }

    /**
     * Creates a string column with a maximum length (VARCHAR). The length is enforced by MySQL; SQLite does not
     * enforce it.
     *
     * @return Column<string>
     * @throws \LogicException if the table already has a column with this name
     * @throws \InvalidArgumentException if the length is not positive
     */
    protected function varchar(string $name, int $length) : Column{
        return $this->column($name, new StringType($length));
    }

    /**
     * Creates a long text column (TEXT).
     *
     * @return Column<string>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function text(string $name) : Column{
        return $this->column($name, new TextType());
    }

    /**
     * Creates a binary column (BLOB on SQLite, LONGBLOB on MySQL).
     *
     * @return Column<string>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function blob(string $name) : Column{
        return $this->column($name, new TextType(true));
    }

    /**
     * Creates a column that stores an array as JSON (TEXT on SQLite, JSON on MySQL).
     *
     * @return Column<array<mixed>>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function json(string $name) : Column{
        return $this->column($name, new JsonType());
    }

    /**
     * Creates a column that stores the backing value of a backed enum.
     *
     * @template E of \BackedEnum
     * @param class-string<E> $class
     * @return Column<E>
     * @throws \LogicException if the table already has a column with this name
     */
    protected function enum(string $name, string $class) : Column{
        return $this->column($name, new EnumType($class));
    }

    /**
     * Adds an index over the columns, named `idx_<table>_<columns>` (cut to 64 characters with a hash suffix when the
     * name is longer, see {@link indexName()}).
     *
     * @param Column<covariant mixed> ...$columns
     *
     * @throws \InvalidArgumentException if there is no column, or a column belongs to another table
     */
    protected function index(Column ...$columns) : void{
        $this->addIndex("idx", $columns, false);
    }

    /**
     * Adds a unique index over the columns, named `uq_<table>_<columns>` (cut to 64 characters like `idx_`).
     *
     * @param Column<covariant mixed> ...$columns
     *
     * @throws \InvalidArgumentException if there is no column, or a column belongs to another table
     */
    protected function uniqueIndex(Column ...$columns) : void{
        $this->addIndex("uq", $columns, true);
    }

    /**
     * Sets a composite primary key over the columns.
     *
     * @param Column<covariant mixed> ...$columns
     *
     * @throws \InvalidArgumentException if there is no column, or a column belongs to another table
     */
    protected function primaryKey(Column ...$columns) : void{
        if($columns === []){
            throw new \InvalidArgumentException("A primary key needs at least one column");
        }
        $order = [];
        foreach($columns as $column){
            $order[] = $this->requireOwnColumn($column)->primaryKey()->getName();
        }
        $this->primaryKeyOrder = $order;
    }

    /**
     * @param Column<covariant mixed> $column
     * @return Column<covariant mixed>
     */
    private function requireOwnColumn(Column $column) : Column{
        if($column->getTable() !== $this){
            throw new \InvalidArgumentException("Column " . $column->getName() . " does not belong to table " . $this->name);
        }
        return $column;
    }

    /** @param array<Column<covariant mixed>> $columns */
    private function addIndex(string $prefix, array $columns, bool $unique) : void{
        if($columns === []){
            throw new \InvalidArgumentException("An index needs at least one column");
        }
        $names = [];
        foreach($columns as $column){
            $names[] = $this->requireOwnColumn($column)->getName();
        }
        $name = self::indexName($prefix . "_" . $this->name . "_" . implode("_", $names));
        $this->indexes[] = new Index($name, $names, $unique);
    }

    /**
     * Keeps a generated index name within the 64 characters that MySQL allows for an identifier: a longer name is cut
     * to 55 characters and gets `_` and the first 8 hex digits of its SHA-1 hash, so two long names that start alike
     * stay different. The same name is used on SQLite, so a database can move between them. A name of 64 characters
     * or less is not changed.
     */
    private static function indexName(string $name) : string{
        if(mb_strlen($name) <= self::MAX_INDEX_NAME){
            return $name;
        }
        return mb_substr($name, 0, self::MAX_INDEX_NAME - 9) . "_" . substr(sha1($name), 0, 8);
    }
}
