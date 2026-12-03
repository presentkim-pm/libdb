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

use Closure;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\driver\Driver;
use kim\present\libdb\QueryResult;

/**
 * A driver that answers from a script and remembers the statements it was sent, to test the SQL that libdb produces
 * for MySQL without a MySQL server.
 */
final class ScriptedDriver implements Driver{
    /** @var list<CompiledQuery> */
    public array $sent = [];

    /** @param Closure(CompiledQuery) : list<array<string, int|float|string|null>> $answer the rows for a statement */
    public function __construct(private readonly Closure $answer){}

    public function execute(CompiledQuery $query) : QueryResult{
        $this->sent[] = $query;
        return new QueryResult(($this->answer)($query));
    }

    public function executeBatch(array $queries, bool $wrap) : array{
        return array_map($this->execute(...), $queries);
    }

    public function close() : void{
    }

    /** @return list<string> the SQL of every statement, in order */
    public function sql() : array{
        return array_map(static fn(CompiledQuery $query) : string => $query->sql, $this->sent);
    }
}
