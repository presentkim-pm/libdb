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

namespace kim\present\libdb\query;

use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\type\ValueCheck;

/** The values of one row of a {@link BatchInsertQuery}. */
final class InsertRow{
    /** @var array<string, Column<covariant mixed>> */
    private array $columns = [];
    /** @var array<string, int|float|string|null> */
    private array $values = [];

    /**
     * Sets the value of a column.
     *
     * @template T
     * @template V of T
     * @param Column<T> $column
     * @param V         $value
     * @return $this
     * @throws \InvalidArgumentException if the value does not have the PHP type of the column
     */
    public function set(Column $column, mixed $value) : self{
        $this->columns[$column->getName()] = $column;
        $this->values[$column->getName()] = ValueCheck::toDatabase(
            $column->getType(),
            $value,
            $column->getTable()->getName() . "." . $column->getName()
        );
        return $this;
    }

    /**
     * Returns the columns that were set, keyed by name.
     *
     * @return array<string, Column<covariant mixed>>
     */
    public function getColumns() : array{
        return $this->columns;
    }

    /**
     * Returns the values that were set as stored in the database, keyed by column name.
     *
     * @return array<string, int|float|string|null>
     */
    public function getValues() : array{
        return $this->values;
    }
}
