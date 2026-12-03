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
use kim\present\libdb\expr\Op;
use kim\present\libdb\expr\ParamBag;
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

    public function testTheStyleOfTheParametersMustMatchThePlaceholders() : void{
        $runner = self::runner(new SqliteDialect());
        try{
            new RawQuery($runner, "SELECT ?", ["a" => 1]);
            self::fail("A map for ? placeholders must be rejected");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("pass a list", $e->getMessage());
            self::assertStringContainsString("not a map", $e->getMessage());
            self::assertStringContainsString("a", $e->getMessage());
        }
        try{
            new RawQuery($runner, "SELECT :a, :b", [1, 2]);
            self::fail("A list for named placeholders must be rejected");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("named placeholders (:a, :b)", $e->getMessage());
            self::assertStringContainsString("not a list", $e->getMessage());
        }
        try{
            new RawQuery($runner, "SELECT 1", ["a" => 1]);
            self::fail("Parameters without placeholders must be rejected");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("no placeholders", $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Expected a list of 2 values");
        new RawQuery($runner, "SELECT ?, ?", [1]);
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

    public function testMysqlHashCommentAndDoubleDashRules() : void{
        $mysql = self::runner(new MysqlDialect());
        $sqlite = self::runner(new SqliteDialect());
        //# starts a comment in MySQL only
        self::assertSame("SELECT 1 # :no\n, ?", (new RawQuery($mysql, "SELECT 1 # :no\n, :a", ["a" => 1]))->getSql());
        self::assertSame("SELECT 1 # ?, ?", (new RawQuery($sqlite, "SELECT 1 # :a, :b", ["a" => 1, "b" => 2]))->getSql());
        //"--" without a following space is a minus in MySQL, a comment in SQLite
        self::assertSame("SELECT 5--?", (new RawQuery($mysql, "SELECT 5--:a", ["a" => 1]))->getSql());
        self::assertSame("SELECT 5--:a", (new RawQuery($sqlite, "SELECT 5--:a", []))->getSql());
        self::assertSame("SELECT 5-- :a\n", (new RawQuery($mysql, "SELECT 5-- :a\n", []))->getSql());
    }

    public function testQuestionMarksInTextAndCommentsAreNotPlaceholders() : void{
        $query = new RawQuery(self::runner(new SqliteDialect()), "SELECT 'a?b', \"?\", ? /* ? */ -- ?\n", [7]);
        self::assertSame([7], $query->getParams());
        $this->expectException(InvalidArgumentException::class);
        new RawQuery(self::runner(new SqliteDialect()), "SELECT '?'", [7]);
    }

    public function testRawExpressionCountsPlaceholdersOutsideText() : void{
        $params = new ParamBag();
        $sql = Op::raw("x = '?' AND y = ? -- ?", [3])->compile(new SqliteDialect(), $params);
        self::assertSame("x = '?' AND y = ? -- ?", $sql);
        self::assertSame([3], $params->toArray());
        $this->expectException(InvalidArgumentException::class);
        Op::raw("x = '?'", [3]);
    }

    public function testEscapeLike() : void{
        self::assertSame("50\\%\\_\\\\x", Op::escapeLike("50%_\\x"));
        self::assertSame("a!%!!", Op::escapeLike("a%!", "!"));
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

    public function testAListParameterExpandsToAParenthesizedPlaceholderList() : void{
        $sqlite = self::runner(new SqliteDialect());
        $named = new RawQuery($sqlite, "SELECT * FROM t WHERE id IN :ids AND name = :name", ["ids" => [1, 2, 3], "name" => "a"]);
        self::assertSame("SELECT * FROM t WHERE id IN (?, ?, ?) AND name = ?", $named->getSql());
        self::assertSame([1, 2, 3, "a"], $named->getParams());

        $positional = new RawQuery($sqlite, "SELECT * FROM t WHERE name = ? AND id IN ?", ["a", [4, null, true]]);
        self::assertSame("SELECT * FROM t WHERE name = ? AND id IN (?, ?, ?)", $positional->getSql());
        self::assertSame(["a", 4, null, 1], $positional->getParams());

        $reused = new RawQuery(self::runner(new MysqlDialect()), "SELECT :ids, :ids", ["ids" => ["x", "y"]]);
        self::assertSame("SELECT (?, ?), (?, ?)", $reused->getSql());
        self::assertSame(["x", "y", "x", "y"], $reused->getParams());
    }

    public function testAnEmptyListParameterMatchesNothing() : void{
        $query = new RawQuery(self::runner(new SqliteDialect()), "SELECT * FROM t WHERE id IN :ids AND a = :a", ["ids" => [], "a" => 1]);
        self::assertSame("SELECT * FROM t WHERE id IN (NULL) AND a = ?", $query->getSql());
        self::assertSame([1], $query->getParams());
    }

    public function testAListIsStillOnePositionalValue() : void{
        $this->expectException(InvalidArgumentException::class);
        new RawQuery(self::runner(new SqliteDialect()), "SELECT ?, ?", [[1, 2]]);
    }
}
