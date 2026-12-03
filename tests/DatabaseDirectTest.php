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

use kim\present\libdb\Database;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\SqlException;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Runs the database in direct mode on in-memory SQLite. */
final class DatabaseDirectTest extends TestCase{
    private Database $db;
    private ?Transaction $leaked = null;

    protected function setUp() : void{
        $this->db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        GeneratorRunner::await($this->db->raw("CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)")->run());
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testRawCrud() : void{
        $id = GeneratorRunner::await($this->db->raw("INSERT INTO t (name) VALUES (:name)", ["name" => "a"])->insertId());
        self::assertSame(1, $id);
        self::assertSame(2, GeneratorRunner::await($this->db->raw("INSERT INTO t (name) VALUES (?)", ["b"])->insertId()));

        self::assertSame(
            [["id" => 1, "name" => "a"], ["id" => 2, "name" => "b"]],
            GeneratorRunner::await($this->db->raw("SELECT * FROM t ORDER BY id")->fetchAll())
        );
        self::assertSame(
            ["id" => 2, "name" => "b"],
            GeneratorRunner::await($this->db->raw("SELECT * FROM t WHERE name = :n", ["n" => "b"])->fetchOne())
        );
        self::assertNull(GeneratorRunner::await($this->db->raw("SELECT * FROM t WHERE id = 99")->fetchOne()));
        self::assertSame(2, GeneratorRunner::await($this->db->raw("UPDATE t SET name = 'z'")->execute()));
        self::assertSame(0, GeneratorRunner::await($this->db->raw("UPDATE t SET name = 'z' WHERE id = 99")->execute()));
    }

    public function testRawDialectMap() : void{
        $rows = GeneratorRunner::await($this->db->raw(["sqlite" => "SELECT 1 AS v", "mysql" => "SELECT 2 AS v"])->fetchAll());
        self::assertSame([["v" => 1]], $rows);
    }

    public function testFailureCarriesTheSql() : void{
        try{
            GeneratorRunner::await($this->db->raw("SELECT * FROM missing_table")->fetchAll());
            self::fail("Expected an exception");
        }catch(SqlException $e){
            self::assertSame("SELECT * FROM missing_table", $e->getSql());
            self::assertStringContainsString("missing_table", $e->getMessage());
        }
    }

    public function testTransactionCommits() : void{
        $value = GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
            yield from $tx->raw("INSERT INTO t (name) VALUES ('a')")->execute();
            return yield from $tx->raw("SELECT COUNT(*) AS c FROM t")->fetchOne();
        }));
        self::assertSame(["c" => 1], $value);
        self::assertSame(1, $this->rowCount());
    }

    public function testTransactionRollsBackAndRethrows() : void{
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
                yield from $tx->raw("INSERT INTO t (name) VALUES ('a')")->execute();
                throw new RuntimeException("body failed");
            }));
            self::fail("Expected an exception");
        }catch(RuntimeException $e){
            self::assertSame("body failed", $e->getMessage());
        }
        self::assertSame(0, $this->rowCount());
        //the slot was released, so the next transaction works
        GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
            return yield from $tx->raw("INSERT INTO t (name) VALUES ('b')")->execute();
        }));
        self::assertSame(1, $this->rowCount());
    }

    public function testFailedStatementRollsBackTheTransaction() : void{
        $this->expectException(SqlException::class);
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
                yield from $tx->raw("INSERT INTO t (name) VALUES ('a')")->execute();
                yield from $tx->raw("INSERT INTO t (name) VALUES (NULL)")->execute();
            }));
        }finally{
            self::assertSame(0, $this->rowCount());
        }
    }

    public function testTransactionCannotBeUsedAfterItFinished() : void{
        GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
            $this->leaked = $tx;
            yield from [];
        }));
        $leaked = $this->leaked;
        self::assertNotNull($leaked);
        $this->expectException(LogicException::class);
        GeneratorRunner::await($leaked->raw("SELECT 1")->fetchAll());
    }

    public function testSecondTransactionWaitsForTheFirst() : void{
        $log = new \ArrayObject();
        $gate = new ManualPromise();

        [$firstDone] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($log, $gate) : \Generator{
            $log->append("first begin");
            yield from $gate->wait();
            yield from $tx->raw("INSERT INTO t (name) VALUES ('first')")->execute();
            $log->append("first end");
        }));
        [$secondDone] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($log) : \Generator{
            $log->append("second begin");
            yield from $tx->raw("INSERT INTO t (name) VALUES ('second')")->execute();
        }));

        self::assertSame(["first begin"], $log->getArrayCopy());
        self::assertFalse($firstDone());
        self::assertFalse($secondDone());

        $gate->resolve();
        self::assertTrue($firstDone());
        self::assertTrue($secondDone());
        self::assertSame(["first begin", "first end", "second begin"], $log->getArrayCopy());
        self::assertSame(2, $this->rowCount());
    }

    public function testQueryOutsideTransactionWaitsForIt() : void{
        $gate = new ManualPromise();
        GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : \Generator{
            yield from $tx->raw("INSERT INTO t (name) VALUES ('a')")->execute();
            yield from $gate->wait();
        }));
        [$done, $result] = GeneratorRunner::start($this->db->raw("SELECT COUNT(*) AS c FROM t")->fetchOne());
        self::assertFalse($done());
        $gate->resolve();
        self::assertTrue($done());
        self::assertSame(["c" => 1], $result());
    }

    public function testMigrateAppliesEachStepOnce() : void{
        $calls = [];
        $steps = [
            2 => function(Transaction $tx) use (&$calls) : \Generator{
                $calls[] = 2;
                yield from $tx->raw("ALTER TABLE t ADD COLUMN extra INTEGER NOT NULL DEFAULT 0")->run();
            },
            1 => function(Transaction $tx) use (&$calls) : \Generator{
                $calls[] = 1;
                yield from $tx->raw("INSERT INTO t (name) VALUES ('seed')")->execute();
            }
        ];
        self::assertSame(2, GeneratorRunner::await($this->db->migrate("test", $steps)));
        self::assertSame(2, GeneratorRunner::await($this->db->migrate("test", $steps)));
        self::assertSame([1, 2], $calls);
        self::assertSame(1, $this->rowCount());

        //another owner has its own version history
        self::assertSame(1, GeneratorRunner::await($this->db->migrate("other", [1 => function(Transaction $tx) : \Generator{
            return yield from $tx->raw("SELECT 1")->fetchAll();
        }])));
    }

    public function testMigrationNameLimitIsEnforced() : void{
        $step = [1 => function(Transaction $tx) : \Generator{
            return yield from $tx->raw("INSERT INTO t (name) VALUES ('x')")->execute();
        }];
        self::assertSame(1, GeneratorRunner::await($this->db->migrate(str_repeat("a", 64), $step)));
        self::assertSame(1, GeneratorRunner::await($this->db->migrate(str_repeat("é", 64), $step)));
        foreach([str_repeat("a", 65), str_repeat("é", 65), ""] as $name){
            try{
                GeneratorRunner::await($this->db->migrate($name, $step));
                self::fail("Expected an InvalidArgumentException");
            }catch(\InvalidArgumentException $e){
                self::assertStringContainsString("Migration name", $e->getMessage());
            }
        }
        self::assertSame(2, $this->rowCount());
    }

    public function testFailedMigrationStepIsNotRecorded() : void{
        $failing = [1 => function(Transaction $tx) : \Generator{
            yield from $tx->raw("INSERT INTO t (name) VALUES ('x')")->execute();
            throw new RuntimeException("step failed");
        }];
        try{
            GeneratorRunner::await($this->db->migrate("test", $failing));
            self::fail("Expected an exception");
        }catch(RuntimeException){
        }
        self::assertSame(0, $this->rowCount());
        $fixed = [1 => function(Transaction $tx) : \Generator{
            return yield from $tx->raw("INSERT INTO t (name) VALUES ('x')")->execute();
        }];
        self::assertSame(1, GeneratorRunner::await($this->db->migrate("test", $fixed)));
        self::assertSame(1, $this->rowCount());
    }

    public function testClosedDatabaseRejectsQueries() : void{
        $this->db->close();
        $this->db->close();
        $this->expectException(\kim\present\libdb\DatabaseClosedException::class);
        GeneratorRunner::await($this->db->raw("SELECT 1")->fetchAll());
    }

    private function rowCount() : int{
        $row = GeneratorRunner::await($this->db->raw("SELECT COUNT(*) AS c FROM t")->fetchOne());
        self::assertIsArray($row);
        $count = $row["c"];
        self::assertIsInt($count);
        return $count;
    }
}
