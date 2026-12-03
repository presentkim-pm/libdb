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

namespace kim\present\libdb\tests;

use Generator;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\Database;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\QueryRunner;
use kim\present\libdb\SqlException;

/** Forwards to a database, but lets chosen batches fail first, to test how the entity layer treats failures. */
final class FlakyRunner implements QueryRunner{
    /** @var list<list<string>> the SQL of every batch that was tried, failed or not */
    public array $batches = [];
    /** How many single statements were sent: a failed batch must not be split when its error is temporary. */
    public int $singles = 0;
    /** @var list<SqlException> the failures of the next batches, in order */
    private array $failures = [];

    public function __construct(private readonly Database $database){}

    /** Makes the next batch fail with the exception. */
    public function failNext(SqlException $e) : void{
        $this->failures[] = $e;
    }

    public function getDialect() : Dialect{
        return $this->database->getDialect();
    }

    public function run(CompiledQuery $query) : Generator{
        $this->singles++;
        return yield from $this->database->run($query);
    }

    public function runBatch(array $queries) : Generator{
        $this->batches[] = array_map(static fn(CompiledQuery $query) : string => $query->sql, $queries);
        $failure = array_shift($this->failures);
        if($failure !== null){
            yield from [];
            throw $failure;
        }
        return yield from $this->database->runBatch($queries);
    }
}
