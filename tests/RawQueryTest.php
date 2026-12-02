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
use InvalidArgumentException;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\dialect\MysqlDialect;
use kim\present\libdb\dialect\SqliteDialect;
use kim\present\libdb\query\RawQuery;
use kim\present\libdb\QueryResult;
use kim\present\libdb\QueryRunner;
use PHPUnit\Framework\TestCase;

final class RawQueryTest extends TestCase{
    private static function runner(Dialect $dialect) : QueryRunner{
        return new class($dialect) implements QueryRunner{
            public function __construct(private readonly Dialect $dialect){}

            public function getDialect() : Dialect{
                return $this->dialect;
            }

            public function run(CompiledQuery $query) : Generator{
                yield from [];
                return new QueryResult();
            }

            public function runBatch(array $queries) : Generator{
                yield from [];
                return array_map(static fn(CompiledQuery $query) : QueryResult => new QueryResult(), $queries);
            }
        };
    }

    public function testNamedParametersBecomeQuestionMarksInOrder() : void{
        $query = new RawQuery(
            self::runner(new SqliteDialect()),
            "SELECT * FROM t WHERE a = :a AND b = :b OR c = :a",
            ["a" => 1, "b" => true]
        );
        self::assertSame("SELECT * FROM t WHERE a = ? AND b = ? OR c = ?", $query->getSql());
        self::assertSame([1, 1, 1], $query->getParams());
    }

    public function testQuotedTextCastsAndCommentsAreLeftAlone() : void{
        $query = new RawQuery(
            self::runner(new SqliteDialect()),
            "SELECT ':no', \":no\", `:no`, 'it''s :no', x::int, :yes /* :no */ -- :no\n, 1",
            ["yes" => "v"]
        );
        self::assertSame(
            "SELECT ':no', \":no\", `:no`, 'it''s :no', x::int, ? /* :no */ -- :no\n, 1",
            $query->getSql()
        );
        self::assertSame(["v"], $query->getParams());
    }

    public function testMysqlBackslashEscapesInStrings() : void{
        $query = new RawQuery(self::runner(new MysqlDialect()), "SELECT 'a\\' :no', :yes", ["yes" => 2]);
        self::assertSame("SELECT 'a\\' :no', ?", $query->getSql());
    }

    public function testPositionalParameters() : void{
        $query = new RawQuery(self::runner(new SqliteDialect()), "SELECT ?, ?", [null, false]);
        self::assertSame([null, 0], $query->getParams());
    }

    public function testMixedStylesAreRejected() : void{
        $this->expectException(InvalidArgumentException::class);
        new RawQuery(self::runner(new SqliteDialect()), "SELECT ?, :a", ["a" => 1]);
    }

    public function testMissingNamedParameterIsRejected() : void{
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(":b");
        new RawQuery(self::runner(new SqliteDialect()), "SELECT :a, :b", ["a" => 1]);
    }

    public function testPositionalCountMustMatch() : void{
        $this->expectException(InvalidArgumentException::class);
        new RawQuery(self::runner(new SqliteDialect()), "SELECT ?, ?", [1]);
    }

    public function testDialectMapPicksTheCurrentDialect() : void{
        $sql = ["sqlite" => "SELECT 1", "mysql" => "SELECT 2"];
        self::assertSame("SELECT 2", RawQuery::create(self::runner(new MysqlDialect()), $sql)->getSql());
        $this->expectException(InvalidArgumentException::class);
        RawQuery::create(self::runner(new SqliteDialect()), ["mysql" => "SELECT 2"]);
    }
}
