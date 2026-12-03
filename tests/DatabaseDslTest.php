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
use kim\present\libdb\Database;
use kim\present\libdb\expr\Op;
use kim\present\libdb\query\InsertRow;
use kim\present\libdb\query\ResultRow;
use kim\present\libdb\tests\dsl\Posts;
use kim\present\libdb\tests\dsl\Scores;
use kim\present\libdb\tests\dsl\Users;
use kim\present\libdb\Transaction;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Runs the typed DSL end to end through {@link Database} in direct mode on in-memory SQLite, or on MySQL (see {@link TestDatabase}). */
#[Group("mysql")]
final class DatabaseDslTest extends TestCase{
    private Database $db;
    private Users $users;
    private Posts $posts;

    protected function setUp() : void{
        $this->db = TestDatabase::open();
        $this->users = new Users();
        $this->posts = new Posts($this->users);
        GeneratorRunner::await($this->db->createMissing($this->users, $this->posts, new Scores()));
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testInsertAndTypedSelect() : void{
        $u = $this->users;
        $id = GeneratorRunner::await($this->db->insert($u)->set($u->name, "alice")->set($u->coins, 10)->insertId());
        self::assertSame(1, $id);

        $row = GeneratorRunner::await($this->db->select($u)->where($u->id->eq($id))->fetchOne());
        self::assertInstanceOf(ResultRow::class, $row);
        self::assertSame("alice", $row->get($u->name));
        self::assertSame(10, $row->get($u->coins));
        self::assertTrue($row->get($u->active));
        self::assertNull($row->get($u->nick));
    }

    public function testUpdateWithPlusAndUpsert() : void{
        $u = $this->users;
        $this->insertUser("alice", 10);

        $changed = GeneratorRunner::await(
            $this->db->update($u)->set($u->coins, $u->coins->plus(5))->where($u->name->eq("alice"))->execute()
        );
        self::assertSame(1, $changed);
        self::assertSame(15, $this->coinsOf("alice"));

        GeneratorRunner::await($this->db->upsert($u, $u->name)->set($u->name, "alice")->set($u->coins, 1)
            ->update($u->coins, $u->coins->plus(Op::excluded($u->coins)))->execute());
        GeneratorRunner::await($this->db->upsert($u, $u->name)->set($u->name, "bob")->set($u->coins, 7)
            ->update($u->coins, $u->coins->plus(Op::excluded($u->coins)))->execute());
        self::assertSame(16, $this->coinsOf("alice"));
        self::assertSame(7, $this->coinsOf("bob"));
        self::assertSame(2, GeneratorRunner::await($this->db->select($u)->count()));
    }

    public function testLikeWithEscapedUserText() : void{
        $u = $this->users;
        foreach(["100%_sure", "100xxsure", "a\\b"] as $name){
            $this->insertUser($name, 1);
        }
        /** @return list<string> */
        $names = function(string $prefix) use ($u) : array{
            $rows = GeneratorRunner::await(
                $this->db->select($u)->where($u->name->like(Op::escapeLike($prefix) . "%", escape: "\\"))->fetchAll()
            );
            self::assertIsArray($rows);
            $out = [];
            foreach($rows as $row){
                self::assertInstanceOf(ResultRow::class, $row);
                $out[] = $row->get($u->name);
            }
            return $out;
        };
        self::assertSame(["100%_sure"], $names("100%_"));
        self::assertSame(["a\\b"], $names("a\\"));
        $all = GeneratorRunner::await($this->db->select($u)->where($u->name->like("100%"))->fetchAll());
        self::assertIsArray($all);
        self::assertCount(2, $all);
    }

    public function testBatchInsert() : void{
        $u = $this->users;
        $affected = GeneratorRunner::await($this->db->batchInsert(
            $u,
            ["a" => 1, "b" => 2, "c" => 3],
            static function(InsertRow $row, int $coins) use ($u) : void{
                $row->set($u->name, "user" . $coins)->set($u->coins, $coins);
            }
        )->execute());
        self::assertSame(3, $affected);
        self::assertSame(3, $this->coinsOf("user3"));
    }

    public function testTransactionRollsBackDslWrites() : void{
        $u = $this->users;
        $this->insertUser("alice", 10);
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use ($u) : Generator{
                yield from $tx->update($u)->set($u->coins, $u->coins->plus(100))->where($u->name->eq("alice"))->execute();
                self::assertSame(110, yield from $this->coinsInTransaction($tx, "alice"));
                throw new RuntimeException("abort");
            }));
            self::fail("Expected an exception");
        }catch(RuntimeException $e){
            self::assertSame("abort", $e->getMessage());
        }
        self::assertSame(10, $this->coinsOf("alice"));
    }

    public function testExecuteReturnsAffectedRowsAndInsertIdReturnsTheId() : void{
        $u = $this->users;
        self::assertSame(1, GeneratorRunner::await($this->db->insert($u)->set($u->name, "a")->execute()));
        self::assertSame(2, GeneratorRunner::await($this->db->insert($u)->set($u->name, "b")->insertId()));
        self::assertSame(
            0,
            GeneratorRunner::await($this->db->insert($u)->set($u->name, "a")->orIgnore()->execute()),
            "a skipped row is 0 affected rows"
        );
        self::assertSame(
            0,
            GeneratorRunner::await($this->db->insert($u)->set($u->name, "a")->orIgnore()->insertId())
        );
        self::assertSame(
            1,
            GeneratorRunner::await($this->db->raw("INSERT INTO users (name) VALUES (?)", ["c"])->execute())
        );
        $id = GeneratorRunner::await($this->db->raw("INSERT INTO users (name) VALUES (?)", ["d"])->insertId());
        self::assertIsInt($id);
        self::assertSame(
            "d",
            GeneratorRunner::await($this->db->select($u, $u->name)->where($u->id->eq($id))->fetchValue())
        );
    }

    public function testTextColumnsAreCaseSensitiveUnlessMarked() : void{
        $table = new class extends \kim\present\libdb\schema\Table{
            /** @var \kim\present\libdb\schema\Column<string> */
            public readonly \kim\present\libdb\schema\Column $exact;
            /** @var \kim\present\libdb\schema\Column<string> */
            public readonly \kim\present\libdb\schema\Column $loose;

            public function __construct(){
                parent::__construct("t_collate");
                $this->exact = $this->varchar("exact", 16)->unique();
                $this->loose = $this->varchar("loose", 16)->caseInsensitive();
            }
        };
        GeneratorRunner::await($this->db->createMissing($table));
        GeneratorRunner::await($this->db->insert($table)->set($table->exact, "Alex")->set($table->loose, "Alex")->execute());
        self::assertFalse(GeneratorRunner::await($this->db->select($table)->where($table->exact->eq("alex"))->exists()));
        self::assertTrue(GeneratorRunner::await($this->db->select($table)->where($table->exact->eq("Alex"))->exists()));
        self::assertTrue(GeneratorRunner::await($this->db->select($table)->where($table->loose->eq("aLEX"))->exists()));
        // "alex" is another value than "Alex" for a unique case-sensitive column
        self::assertSame(
            1,
            GeneratorRunner::await($this->db->insert($table)->set($table->exact, "alex")->set($table->loose, "x")->execute())
        );
    }

    public function testRawListParametersRunOnTheDatabase() : void{
        foreach(["a", "b", "c", "d"] as $name){
            $this->insertUser($name, 0);
        }
        $rows = GeneratorRunner::await(
            $this->db->raw("SELECT name FROM users WHERE name IN :names ORDER BY name", ["names" => ["a", "c", "zz"]])->fetchAll()
        );
        self::assertSame([["name" => "a"], ["name" => "c"]], $rows);
        self::assertSame(
            [],
            GeneratorRunner::await($this->db->raw("SELECT name FROM users WHERE name IN ?", [[]])->fetchAll())
        );
    }

    public function testFetchValue() : void{
        $u = $this->users;
        $this->insertUser("a", 5);
        $this->insertUser("b", 7);
        $sum = $u->coins->sum();
        self::assertEquals(12, GeneratorRunner::await($this->db->select($u, $sum)->fetchValue()));
        self::assertSame("a", GeneratorRunner::await($this->db->select($u, $u->name)->orderBy($u->name)->fetchValue()));
        self::assertNull(GeneratorRunner::await($this->db->select($u, $u->name)->where($u->id->eq(99))->fetchValue()));
        self::assertEquals(12, GeneratorRunner::await($this->db->raw("SELECT SUM(coins) FROM users")->fetchValue()));
        self::assertSame(2, GeneratorRunner::await($this->db->raw("SELECT COUNT(*) AS n FROM users")->fetchValue()));
        self::assertNull(GeneratorRunner::await($this->db->raw("SELECT name FROM users WHERE id = 99")->fetchValue()));
    }

    public function testTransactionCommitsDslWrites() : void{
        $u = $this->users;
        $this->insertUser("alice", 10);
        $newId = GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use ($u) : Generator{
            yield from $tx->update($u)->set($u->coins, $u->coins->minus(4))->where($u->name->eq("alice"))->execute();
            return yield from $tx->insert($u)->set($u->name, "bob")->set($u->coins, 4)->insertId();
        }));
        self::assertSame(2, $newId);
        self::assertSame(6, $this->coinsOf("alice"));
        self::assertSame(4, $this->coinsOf("bob"));
    }

    public function testMigrateWithDslTables() : void{
        $u = $this->users;
        $steps = [
            1 => static function(Transaction $tx) use ($u) : Generator{
                yield from $tx->insert($u)->set($u->name, "seed")->set($u->coins, 1)->execute();
            },
            2 => static function(Transaction $tx) use ($u) : Generator{
                yield from $tx->update($u)->set($u->coins, $u->coins->plus(1))->where($u->name->eq("seed"))->execute();
            }
        ];
        self::assertSame(2, GeneratorRunner::await($this->db->migrate("dsl", $steps)));
        self::assertSame(2, GeneratorRunner::await($this->db->migrate("dsl", $steps)));
        self::assertSame(2, $this->coinsOf("seed"));
    }

    private function insertUser(string $name, int $coins) : void{
        $u = $this->users;
        GeneratorRunner::await($this->db->insert($u)->set($u->name, $name)->set($u->coins, $coins)->execute());
    }

    private function coinsOf(string $name) : int{
        $u = $this->users;
        $row = GeneratorRunner::await($this->db->select($u, $u->coins)->where($u->name->eq($name))->fetchOne());
        self::assertInstanceOf(ResultRow::class, $row);
        return $row->get($u->coins);
    }

    /** @return Generator<mixed, mixed, mixed, int> */
    private function coinsInTransaction(Transaction $tx, string $name) : Generator{
        $u = $this->users;
        $row = yield from $tx->select($u, $u->coins)->where($u->name->eq($name))->fetchOne();
        self::assertInstanceOf(ResultRow::class, $row);
        return $row->get($u->coins);
    }
}
