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

use Closure;
use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\expr\ParamBag;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SqlException;

/**
 * Builds and runs INSERTs of many rows, several rows per statement.
 * Create it with `$db->batchInsert($table, $items, $mapper)`.
 *
 * @template TItem
 */
final class BatchInsertQuery{
    /** Most rows in one statement. */
    private const int CHUNK_SIZE = 500;
    /** Most parameters in one statement, below the limit of SQLite (32766) and MySQL (65535). */
    private const int MAX_PARAMS = 30000;

    private bool $orIgnore = false;

    /**
     * @internal use `$db->batchInsert()`
     *
     * @param iterable<TItem>                  $items  the rows to insert
     * @param Closure(InsertRow, TItem): void  $mapper sets the columns of a row from an item
     */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly Table $table,
        private readonly iterable $items,
        private readonly Closure $mapper
    ){}

    /**
     * Skips the rows that violate a unique constraint instead of failing.
     *
     * @return $this
     */
    public function orIgnore() : self{
        $this->orIgnore = true;
        return $this;
    }

    /**
     * Compiles the statements without running them. There is none if there are no items.
     *
     * @return list<CompiledQuery>
     * @throws \InvalidArgumentException if the rows do not all set the same columns
     */
    public function compile() : array{
        $dialect = $this->runner->getDialect();

        $names = null;
        $rows = [];
        foreach($this->items as $item){
            $row = new InsertRow();
            ($this->mapper)($row, $item);
            $values = $row->getValues();
            if($names === null){
                if($values === []){
                    throw new \InvalidArgumentException("A batch insert row must set at least one column");
                }
                $names = array_keys($values);
            }elseif(count($values) !== count($names) || array_diff_key($values, array_flip($names)) !== []){
                throw new \InvalidArgumentException(
                    "Every row of a batch insert must set the same columns: expected " . implode(", ", $names)
                    . ", got " . implode(", ", array_keys($values))
                );
            }
            $ordered = [];
            foreach($names as $name){
                $ordered[] = $values[$name];
            }
            $rows[] = $ordered;
        }
        if($names === null){
            return [];
        }

        $head = $dialect->compileInsertPrefix($this->orIgnore) . " " . $dialect->quoteIdentifier($this->table->getName())
            . " (" . implode(", ", array_map($dialect->quoteIdentifier(...), $names)) . ") VALUES ";
        $placeholders = "(" . implode(", ", array_fill(0, count($names), "?")) . ")";

        $queries = [];
        foreach(array_chunk($rows, max(1, min(self::CHUNK_SIZE, intdiv(self::MAX_PARAMS, count($names))))) as $chunk){
            $params = new ParamBag();
            foreach($chunk as $row){
                foreach($row as $value){
                    $params->add($value);
                }
            }
            $queries[] = new CompiledQuery(
                $head . implode(", ", array_fill(0, count($chunk), $placeholders)),
                $params->toArray(),
                QueryMode::CHANGE
            );
        }
        return $queries;
    }

    /**
     * Runs the statements and returns the total number of affected rows.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws \InvalidArgumentException if the rows do not all set the same columns
     */
    public function execute() : Generator{
        $affected = 0;
        foreach($this->compile() as $query){
            $result = yield from $this->runner->run($query);
            $affected += $result->affectedRows;
        }
        return $affected;
    }
}
