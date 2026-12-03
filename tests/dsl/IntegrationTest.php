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

namespace kim\present\libdb\tests\dsl;

use kim\present\libdb\Database;
use kim\present\libdb\dialect\SqliteDialect;
use kim\present\libdb\expr\Op;
use kim\present\libdb\query\InsertRow;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\TestDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SQLite3;

/** Runs the DSL on an in-memory SQLite database, or on MySQL when LIBDB_TEST_DIALECT=mysql (see TestDatabase). */
#[Group("mysql")]
final class IntegrationTest extends TestCase{
    private TestRunner|Database $db;
    private Users $users;
    private Posts $posts;

    protected function tearDown() : void{
        if($this->db instanceof Database){
            $this->db->close();
        }
    }

    protected function setUp() : void{
        //the default run keeps the runner of the DSL tests; a MySQL run goes through the real database and driver
        $this->db = TestDatabase::isMysql() ? TestDatabase::open() : new TestRunner(new SqliteDialect(), new SQLite3(":memory:"));
        $this->users = new Users();
        $this->posts = new Posts($this->users);
        Sync::run($this->db->createMissing($this->users, $this->posts, new Scores()));
    }

    private function insertUser(string $name, int $coins = 0) : int{
        return Sync::run($this->db->insert($this->users)->set($this->users->name, $name)->set($this->users->coins, $coins)->insertId());
    }

    public function testCreateMissingIsIdempotent() : void{
        Sync::run($this->db->createMissing($this->users, $this->posts));
        self::assertSame(0, Sync::run($this->db->select($this->users)->count()));
    }

    public function testInsertReturnsGeneratedIdAndDefaultsApply() : void{
        $u = $this->users;
        self::assertSame(1, $this->insertUser("alice", 10));
        self::assertSame(2, $this->insertUser("bob"));

        $row = Sync::run($this->db->select($u)->where($u->name->eq("bob"))->fetchOne());
        self::assertNotNull($row);
        self::assertSame(2, $row->get($u->id));
        self::assertSame(0, $row->get($u->coins));
        self::assertNull($row->get($u->nick));
        self::assertTrue($row->get($u->active));
        self::assertSame(Rank::MEMBER, $row->get($u->rank));
        self::assertNull($row->get($u->data));
        self::assertSame("bob", $row->toArray()["name"]);
    }

    public function testTypedRoundTrip() : void{
        $u = $this->users;
        Sync::run($this->db->insert($u)
            ->set($u->name, "carol")
            ->set($u->nick, "c")
            ->set($u->active, false)
            ->set($u->rank, Rank::ADMIN)
            ->set($u->data, ["a" => [1, 2], "b" => "x"])
            ->execute());
        $row = Sync::run($this->db->select($u)->where($u->rank->eq(Rank::ADMIN))->where($u->active->eq(false))->fetchOne());
        self::assertNotNull($row);
        self::assertSame("c", $row->get($u->nick));
        self::assertFalse($row->get($u->active));
        self::assertSame(Rank::ADMIN, $row->get($u->rank));
        self::assertSame(["a" => [1, 2], "b" => "x"], $row->get($u->data));
    }

    public function testSelectWhereOrderLimit() : void{
        $u = $this->users;
        foreach(["a" => 5, "b" => 30, "c" => 20, "d" => 10] as $name => $coins){
            $this->insertUser($name, $coins);
        }
        $rows = Sync::run($this->db->select($u, $u->name)->where($u->coins->gte(10))->orderBy($u->coins->desc())->limit(2, 1)->fetchAll());
        self::assertSame(["c", "d"], array_map(static fn($row) => $row->get($u->name), $rows));
    }

    public function testUpdateWithArithmetic() : void{
        $u = $this->users;
        $this->insertUser("a", 5);
        $this->insertUser("b", 5);
        $changed = Sync::run($this->db->update($u)->set($u->coins, $u->coins->plus(10))->where($u->name->eq("a"))->execute());
        self::assertSame(1, $changed);
        $coins = Sync::run($this->db->select($u, $u->coins)->orderBy($u->name)->fetchAll());
        self::assertSame([15, 5], array_map(static fn($row) => $row->get($u->coins), $coins));
    }

    public function testUpsert() : void{
        $u = $this->users;
        Sync::run($this->db->upsert($u, $u->name)->set($u->name, "a")->set($u->coins, 5)->execute());
        Sync::run($this->db->upsert($u, $u->name)->set($u->name, "a")->set($u->coins, 7)->execute());
        Sync::run($this->db->upsert($u, $u->name)->set($u->name, "a")->set($u->coins, 3)
            ->update($u->coins, $u->coins->plus(Op::excluded($u->coins)))->execute());
        self::assertSame(1, Sync::run($this->db->select($u)->count()));
        $row = Sync::run($this->db->select($u, $u->coins)->fetchOne());
        self::assertNotNull($row);
        self::assertSame(10, $row->get($u->coins));
        // Only the key is set: the existing row stays as it is
        Sync::run($this->db->upsert($u, $u->name)->set($u->name, "a")->execute());
        self::assertSame(1, Sync::run($this->db->select($u)->count()));
    }

    public function testBatchInsert() : void{
        $u = $this->users;
        $affected = Sync::run($this->db->batchInsert($u, range(1, 1100), static function(InsertRow $row, int $i) use ($u) : void{
            $row->set($u->name, "user" . $i)->set($u->coins, $i);
        })->execute());
        self::assertSame(1100, $affected);
        self::assertSame(1100, Sync::run($this->db->select($u)->count()));
        $total = $u->coins->sum();
        $sum = Sync::run($this->db->select($u, $total)->fetchOne());
        self::assertNotNull($sum);
        self::assertSame(1100 * 1101 / 2, $sum->get($total));
    }

    public function testBatchInsertOrIgnoreAndEmpty() : void{
        $u = $this->users;
        $this->insertUser("dup");
        $mapper = static function(InsertRow $row, string $name) use ($u) : void{
            $row->set($u->name, $name);
        };
        self::assertSame(1, Sync::run($this->db->batchInsert($u, ["dup", "new"], $mapper)->orIgnore()->execute()));
        self::assertSame(0, Sync::run($this->db->batchInsert($u, [], $mapper)->execute()));
    }

    public function testDeleteGuard() : void{
        $u = $this->users;
        $this->insertUser("a");
        $this->insertUser("b");
        try{
            Sync::run($this->db->delete($u)->execute());
            self::fail("Expected a LogicException");
        }catch(\LogicException){
        }
        self::assertSame(1, Sync::run($this->db->delete($u)->where($u->name->eq("a"))->execute()));
        self::assertSame(1, Sync::run($this->db->delete($u)->all()->execute()));
        self::assertSame(0, Sync::run($this->db->select($u)->count()));
    }

    public function testCountAndExists() : void{
        $u = $this->users;
        self::assertFalse(Sync::run($this->db->select($u)->exists()));
        $this->insertUser("a", 1);
        $this->insertUser("b", 2);
        self::assertSame(2, Sync::run($this->db->select($u)->count()));
        self::assertSame(1, Sync::run($this->db->select($u)->where($u->coins->gt(1))->count()));
        self::assertTrue(Sync::run($this->db->select($u)->where($u->coins->gt(1))->exists()));
        self::assertFalse(Sync::run($this->db->select($u)->where($u->coins->gt(2))->exists()));
        self::assertSame(2, Sync::run($this->db->select($u)->limit(5)->count()));
    }

    public function testJoinAndForeignKeys() : void{
        $u = $this->users;
        $p = $this->posts;
        $alice = $this->insertUser("alice");
        $bob = $this->insertUser("bob");
        Sync::run($this->db->insert($p)->set($p->userId, $alice)->set($p->title, "first")->execute());
        Sync::run($this->db->insert($p)->set($p->userId, $alice)->set($p->title, "second")->execute());

        $rows = Sync::run($this->db->select($u, $u->name, $p->title)
            ->innerJoin($p, $p->userId->eq($u->id))->orderBy($p->title)->fetchAll());
        self::assertCount(2, $rows);
        self::assertSame("alice", $rows[0]->get($u->name));
        self::assertSame("first", $rows[0]->get($p->title));

        $postCount = $p->id->count();
        $counts = Sync::run($this->db->select($u, $u->name, $postCount)
            ->leftJoin($p, $p->userId->eq($u->id))->groupBy($u->name)->orderBy($u->name)->fetchAll());
        self::assertSame([2, 0], array_map(static fn($row) => $row->get($postCount), $counts));

        // The foreign key is enforced and cascades
        try{
            Sync::run($this->db->insert($p)->set($p->userId, 999)->set($p->title, "orphan")->execute());
            self::fail("Expected a SqlException");
        }catch(SqlException $e){
            self::assertStringContainsString("INSERT INTO", $e->getSql());
        }
        Sync::run($this->db->delete($u)->where($u->id->eq($alice))->execute());
        self::assertSame(0, Sync::run($this->db->select($p)->count()));
        self::assertSame($bob, Sync::run($this->db->select($u, $u->id)->fetchOne())?->get($u->id));
    }

    public function testRowGetFindsColumnByName() : void{
        $u = $this->users;
        $this->insertUser("a", 4);
        $row = Sync::run($this->db->select($u)->fetchOne());
        self::assertNotNull($row);
        self::assertSame(4, $row->get($u->coins));
        $this->expectException(\InvalidArgumentException::class);
        $row->get($this->posts->title);
    }

    public function testSqlExceptionCarriesSql() : void{
        $this->insertUser("a");
        try{
            $this->insertUser("a");
            self::fail("Expected a SqlException");
        }catch(SqlException $e){
            self::assertStringContainsString("INSERT INTO", $e->getSql());
            self::assertStringContainsString("users", $e->getSql());
        }
    }
}
