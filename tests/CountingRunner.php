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

/** Forwards to a database and remembers what was sent, to test how many queries something needs. */
final class CountingRunner implements QueryRunner{
    /** @var list<list<string>> the SQL of each round trip, one entry per statement */
    public array $roundTrips = [];

    public function __construct(private readonly Database $database){}

    public function getDialect() : Dialect{
        return $this->database->getDialect();
    }

    public function run(CompiledQuery $query) : Generator{
        $this->roundTrips[] = [$query->sql];
        return yield from $this->database->run($query);
    }

    public function runBatch(array $queries) : Generator{
        $this->roundTrips[] = array_map(static fn(CompiledQuery $query) : string => $query->sql, $queries);
        return yield from $this->database->runBatch($queries);
    }

    /** Forgets what was recorded so far. */
    public function reset() : void{
        $this->roundTrips = [];
    }
}
