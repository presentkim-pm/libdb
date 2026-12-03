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

use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\expr\ParamBag;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SqlException;

/** Builds and runs a DELETE. Create it with `$db->delete($table)`. */
final class DeleteQuery{
    use WhereTrait;

    private bool $all = false;

    /** @internal use `$db->delete()` */
    public function __construct(
        private readonly QueryRunner $runner,
        private readonly Table $table
    ){}

    /**
     * Allows the query to delete every row of the table when it has no condition.
     *
     * @return $this
     */
    public function all() : self{
        $this->all = true;
        return $this;
    }

    /**
     * Compiles the query without running it.
     *
     * @throws \LogicException if there is no condition and {@link all()} was not called
     */
    public function compile() : CompiledQuery{
        $dialect = $this->runner->getDialect();
        $params = new ParamBag();
        $where = $this->compileWhere($dialect, $params);
        if($where === "" && !$this->all){
            throw new \LogicException("Refusing to delete every row of " . $this->table->getName() . ": add a where() or call all()");
        }
        $sql = "DELETE FROM " . $dialect->quoteIdentifier($this->table->getName()) . $where;
        return new CompiledQuery($sql, $params->toArray(), QueryMode::CHANGE);
    }

    /**
     * Runs the query and returns the number of affected rows.
     *
     * @return Generator<mixed, mixed, mixed, int>
     * @throws SqlException if the database rejects the query
     * @throws \kim\present\libdb\DatabaseClosedException if the database is closed
     * @throws \LogicException see {@link compile()}
     */
    public function execute() : Generator{
        $result = yield from $this->runner->run($this->compile());
        return $result->affectedRows;
    }
}
