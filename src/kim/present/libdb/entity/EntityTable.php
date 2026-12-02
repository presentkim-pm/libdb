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

namespace kim\present\libdb\entity;

use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;
use kim\present\libdb\schema\type\ColumnType;

/**
 * The table built from an entity class, so that the DSL and the dialects work with entities as they do with tables.
 *
 * @internal built by {@link EntityMetadata}
 */
final class EntityTable extends Table{
    /**
     * Adds a column.
     *
     * @param ColumnType<mixed> $type
     *
     * @return Column<mixed>
     * @throws \LogicException if the table already has a column with this name
     */
    public function addColumn(string $name, ColumnType $type) : Column{
        return $this->column($name, $type);
    }

    /**
     * Adds an index over the columns.
     *
     * @param Column<mixed> ...$columns
     */
    public function addIndex(bool $unique, Column ...$columns) : void{
        if($unique){
            $this->uniqueIndex(...$columns);
        }else{
            $this->index(...$columns);
        }
    }
}
