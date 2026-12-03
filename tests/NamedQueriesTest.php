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

use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\psf\PsfParser;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\Sync;
use kim\present\libdb\Transaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The libasynql query files of a real plugin (tests/fixtures/psf), run on SQLite or MySQL. */
#[Group("mysql")]
final class NamedQueriesTest extends TestCase{
    private Database $db;

    protected function setUp() : void{
        $this->db = TestDatabase::open();
        $stream = fopen(__DIR__ . "/fixtures/psf/mysql.sql", "r");
        self::assertIsResource($stream);
        $this->db->loadQueries([
            "sqlite" => (string) file_get_contents(__DIR__ . "/fixtures/psf/sqlite.sql"),
            "mysql" => $stream
        ]);
        GeneratorRunner::await($this->db->namedBatch("homes.init"));
        GeneratorRunner::await($this->db->namedBatch("warps.init"));
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testHomesRoundTrip() : void{
        $db = $this->db;
        $set = ["owner" => "Steve", "name" => "base", "world" => "world", "x" => 1.5, "y" => 64, "z" => -3.0];
        self::assertGreaterThanOrEqual(1, GeneratorRunner::await($db->named("homes.set", $set)->execute()));
        $rows = GeneratorRunner::await($db->named("homes.get", ["owner" => "Steve", "name" => "base"])->fetchAll());
        self::assertSame([["name" => "base", "world" => "world", "x" => 1.5, "y" => 64.0, "z" => -3.0]], $rows);
        self::assertSame(1, GeneratorRunner::await($db->named("homes.count", ["owner" => "Steve"])->fetchValue()));
        // overwriting a home does not add one
        GeneratorRunner::await($db->named("homes.set", ["x" => 9.0] + $set)->execute());
        self::assertSame(1, GeneratorRunner::await($db->named("homes.count", ["owner" => "Steve"])->fetchValue()));
        self::assertSame(1, GeneratorRunner::await($db->named("homes.rename", ["owner" => "Steve", "old" => "base", "new" => "hq"])->execute()));
        self::assertSame([["name" => "hq"]], GeneratorRunner::await($db->named("homes.list", ["owner" => "Steve"])->fetchAll()));
        self::assertSame(1, GeneratorRunner::await($db->named("homes.delete", ["owner" => "Steve", "name" => "hq"])->execute()));
        self::assertSame(0, GeneratorRunner::await($db->named("homes.count", ["owner" => "Steve"])->fetchValue()));
    }

    public function testDefaultsAndListVariables() : void{
        $db = $this->db;
        foreach(["a", "b", "c", "d", "e", "f", "g"] as $i => $name){
            $id = GeneratorRunner::await($db->named("warps.add", [
                "name" => $name, "world" => "w", "x" => 0, "y" => 0, "z" => 0
            ])->insertId());
            for($j = 0; $j < $i; ++$j){
                GeneratorRunner::await($db->named("warps.use", ["id" => $id])->execute());
            }
        }
        $top = GeneratorRunner::await($db->named("warps.top")->fetchAll());
        self::assertIsArray($top);
        self::assertCount(5, $top, "the default of :limit is 5");
        self::assertSame(["name" => "g", "uses" => 6], $top[0]);
        self::assertCount(2, self::rows(GeneratorRunner::await($db->named("warps.top", ["limit" => 2])->fetchAll())));
        $some = self::rows(GeneratorRunner::await($db->named("warps.by-names", ["names" => ["b", "d", "zz"]])->fetchAll()));
        self::assertSame(["b", "d"], array_column($some, "name"));
        self::assertSame([], self::rows(GeneratorRunner::await($db->named("warps.by-names", ["names" => []])->fetchAll())));
    }

    public function testNamedQueryOnATransaction() : void{
        $db = $this->db;
        $args = ["owner" => "Alex", "name" => "x", "world" => "w", "x" => 0, "y" => 0, "z" => 0];
        try{
            GeneratorRunner::await($db->transaction(function(Transaction $tx) use ($db, $args) : \Generator{
                yield from $db->named("homes.set", $args)->using($tx)->execute();
                throw new \RuntimeException("roll back");
            }));
            self::fail("the transaction must fail");
        }catch(\RuntimeException){
        }
        self::assertSame(0, GeneratorRunner::await($db->named("homes.count", ["owner" => "Alex"])->fetchValue()));
    }

    public function testArgumentsAreChecked() : void{
        $db = $this->db;
        $cases = [
            ["homes.get", ["owner" => "a"], "Missing value for :name"],
            ["homes.get", ["owner" => "a", "name" => "b", "extra" => 1], "has no variable :extra"],
            ["homes.get", ["owner" => 5, "name" => "b"], "homes.get :owner expects string, int given"],
            ["warps.top", ["limit" => "5"], "warps.top :limit expects int, string given"],
            ["warps.by-names", ["names" => "a"], "expects a list of string"],
            ["warps.by-names", ["names" => ["a", 1]], "expects items of list:string"],
            ["nope.nothing", [], "No query named \"nope.nothing\""],
        ];
        if(!TestDatabase::isMysql()){
            // only the SQLite fixture splits homes.init into two statements
            $cases[] = ["homes.init", [], "has 2 statements: run it with namedBatch()"];
        }
        foreach($cases as [$name, $args, $message]){
            try{
                $db->named($name, $args);
                self::fail($name . " must be rejected");
            }catch(InvalidArgumentException $e){
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testNamedQueriesNeedLoadQueries() : void{
        $db = TestDatabase::open();
        try{
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage("call loadQueries() first");
            $db->named("a.b");
        }finally{
            $db->close();
        }
    }

    public function testLoadingTheSameNameTwiceOrWithoutTheDialectFails() : void{
        try{
            $this->db->loadQueries(["sqlite" => "-- #{ homes\n-- #  { init\nSELECT 1;\n-- #  }\n-- #}\n", "mysql" => "-- #{ homes\n-- #  { init\nSELECT 1;\n-- #  }\n-- #}\n"]);
            self::fail("homes.init exists");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("homes.init was loaded already", $e->getMessage());
        }
        $other = TestDatabase::isMysql() ? "sqlite" : "mysql";
        try{
            $this->db->loadQueries([$other => "-- #{ x\n-- #  { y\nSELECT 1;\n-- #  }\n-- #}\n"]);
            self::fail("no file for the dialect");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("No queries were given for the dialect", $e->getMessage());
        }
    }

    public function testAStatementOfABatchThatFailsRollsBackTheOthers() : void{
        $this->db->loadQueries([
            "sqlite" => "-- #{ t\n-- #  { two\n-- #    :v int\nINSERT INTO homes (owner, name, world, x, y, z, created) VALUES ('o', 'n', 'w', 0, 0, 0, :v);\n-- #&\nINSERT INTO missing_table VALUES (1);\n-- #  }\n-- #}\n",
            "mysql" => "-- #{ t\n-- #  { two\n-- #    :v int\nINSERT INTO homes (owner, name, world, x, y, z, created) VALUES ('o', 'n', 'w', 0, 0, 0, :v);\n-- #&\nINSERT INTO missing_table VALUES (1);\n-- #  }\n-- #}\n"
        ]);
        try{
            GeneratorRunner::await($this->db->namedBatch("t.two", ["v" => 1]));
            self::fail("the second statement fails");
        }catch(SqlException){
        }
        self::assertSame(0, GeneratorRunner::await($this->db->raw("SELECT COUNT(*) FROM homes")->fetchValue()));
    }

    public function testNamedBatchReturnsOneEmptyResultPerStatement() : void{
        // the documented contract of the public QueryResult: the list is as long as the statement list, the results are empty
        $results = Sync::run($this->db->namedBatch("homes.init"));
        // homes.init has two statements in the SQLite fixture and one in the MySQL fixture
        self::assertCount(TestDatabase::isMysql() ? 1 : 2, $results);
        foreach($results as $result){
            self::assertSame([], $result->rows);
            self::assertSame(0, $result->affectedRows);
            self::assertNull($result->insertId);
        }
    }

    public function testParserReadsGroupsParamsAndStatements() : void{
        $queries = PsfParser::parse((string) file_get_contents(__DIR__ . "/fixtures/psf/sqlite.sql"), "sqlite");
        self::assertSame(
            ["homes.init", "homes.set", "homes.get", "homes.list", "homes.count", "homes.delete", "homes.rename", "warps.init", "warps.add", "warps.get", "warps.use", "warps.top", "warps.by-names"],
            array_keys($queries)
        );
        self::assertCount(2, $queries["homes.init"]->statements);
        self::assertStringStartsWith("CREATE TABLE IF NOT EXISTS homes", $queries["homes.init"]->statements[0]);
        self::assertStringEndsWith(")", $queries["homes.init"]->statements[0], "the trailing semicolon is dropped");
        self::assertSame(["owner", "name", "world", "x", "y", "z"], array_keys($queries["homes.set"]->params));
        $limit = $queries["warps.top"]->params["limit"];
        self::assertTrue($limit->hasDefault);
        self::assertSame(5, $limit->default);
        $names = $queries["warps.by-names"]->params["names"];
        self::assertTrue($names->list);
        self::assertSame("string", $names->type);
    }

    /** @return list<array<string, int|float|string|null>> */
    private static function rows(mixed $rows) : array{
        self::assertIsArray($rows);
        $list = [];
        foreach($rows as $row){
            self::assertIsArray($row);
            $clean = [];
            foreach($row as $key => $value){
                self::assertIsString($key);
                self::assertTrue($value === null || is_scalar($value));
                $clean[$key] = is_bool($value) ? (int) $value : $value;
            }
            $list[] = $clean;
        }
        return $list;
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedFiles() : iterable{
        yield "unclosed" => ["-- #{ a\nSELECT 1;\n", "never closed"];
        yield "stray close" => ["-- #}\n", "without a matching"];
        yield "sql outside" => ["SELECT 1;\n", "SQL outside of a query"];
        yield "bad variable" => ["-- #{ a\n-- #    :x blob\nSELECT 1;\n-- #}\n", "cannot read the variable"];
        yield "bad default" => ["-- #{ a\n-- #    :x int abc\nSELECT :x;\n-- #}\n", "not a valid int default"];
        yield "duplicate variable" => ["-- #{ a\n-- #    :x int\n-- #    :x int\nSELECT :x;\n-- #}\n", "declared twice"];
        yield "duplicate query" => ["-- #{ a\nSELECT 1;\n-- #}\n-- #{ a\nSELECT 2;\n-- #}\n", "defined twice"];
        yield "other dialect" => ["-- #! mysql\n-- #{ a\nSELECT 1;\n-- #}\n", "for the dialect \"mysql\""];
        yield "unknown directive" => ["-- #{ a\n-- #  ? x\nSELECT 1;\n-- #}\n", "unknown directive"];
        yield "empty query" => ["-- #{ a\n-- #}\n", "has no SQL"];
        yield "sql and children" => ["-- #{ a\nSELECT 1;\n-- #  { b\nSELECT 2;\n-- #  }\n-- #}\n", "starts inside a query that has SQL"];
        yield "list default" => ["-- #{ a\n-- #    :x list:int 1\nSELECT 1;\n-- #}\n", "list variable cannot have a default"];
    }

    #[DataProvider("malformedFiles")]
    public function testMalformedFilesNameTheProblem(string $contents, string $message) : void{
        try{
            PsfParser::parse($contents, "sqlite", "test.sql");
            self::fail("expected a rejection");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString($message, $e->getMessage());
            self::assertStringContainsString("test.sql", $e->getMessage());
        }
    }

    public function testNullableVariablesAndBooleanDefaults() : void{
        $queries = PsfParser::parse(
            "-- #{ q\n-- #    :note ?string null\n-- #    :on bool true\n-- #    :ratio float 1\nSELECT :note, :on, :ratio;\n-- #}\n",
            "sqlite"
        );
        $bound = $queries["q"]->bind([]);
        self::assertSame(["note" => null, "on" => true, "ratio" => 1.0], $bound);
        self::assertSame(["note" => "x", "on" => false, "ratio" => 2.5], $queries["q"]->bind(["note" => "x", "on" => false, "ratio" => 2.5]));
    }
}
