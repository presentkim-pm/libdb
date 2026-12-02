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
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\query\ResultRow;
use kim\present\libdb\tests\dsl\Rank;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\tests\dsl\Users;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Runs the entity layer end to end on a direct database. */
final class EntityTest extends TestCase{
    private Database $db;
    private Users $users;

    protected function setUp() : void{
        $this->db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        $this->users = new Users();
        GeneratorRunner::await($this->db->createMissing($this->users));
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testCreateReturnsIdAndDefaults() : void{
        $user = $this->createUser("Steve");
        self::assertSame(1, $user->id);
        self::assertSame(1, $user->getId());
        self::assertSame("Steve", $user->name);
        self::assertSame(0, $user->coins);
        self::assertNull($user->nick);
        self::assertTrue($user->active);
        self::assertSame(Rank::MEMBER, $user->rank);
        self::assertFalse(isset($user->nick));
        self::assertTrue(isset($user->name));
        self::assertFalse($user->isDirty());
        self::assertSame("Steve", $this->dbValue(1, "name"));
    }

    public function testReadingAnUnsetPropertyWhileCreatingFails() : void{
        $repo = $this->db->entities(User::class);
        $this->expectException(LogicException::class);
        GeneratorRunner::await($repo->create(static function(User $user) : void{
            self::assertSame("", $user->name);
        }));
    }

    public function testFindByIdReturnsTheSameObject() : void{
        $created = $this->createUser("Steve");
        $repo = $this->db->entities(User::class);
        self::assertSame($created, $this->one($repo->findById(1)));
        self::assertSame($created, $this->one($this->db->entities(User::class)->findById(1)));
        self::assertNull($this->one($repo->findById(99)));
    }

    public function testChangesAreSentOnlyByFlush() : void{
        $user = $this->createUser("Steve");
        $user->coins += 10;
        $user->name = "Alex";
        self::assertTrue($user->isDirty());
        self::assertSame(0, $this->dbValue(1, "coins"));
        self::assertSame("Steve", $this->dbValue(1, "name"));

        GeneratorRunner::await($user->save());
        self::assertFalse($user->isDirty());
        self::assertSame(10, $this->dbValue(1, "coins"));
        self::assertSame("Alex", $this->dbValue(1, "name"));
    }

    public function testFlushUpdatesOnlyTheDirtyColumns() : void{
        $user = $this->createUser("Steve");
        GeneratorRunner::await($this->db->raw("UPDATE users SET coins = 500 WHERE id = 1")->run());
        $user->nick = "S";
        GeneratorRunner::await($this->db->flush());
        self::assertSame("S", $this->dbValue(1, "nick"));
        self::assertSame(500, $this->dbValue(1, "coins"));
    }

    public function testSettingTheSameValueIsNotDirty() : void{
        $user = $this->createUser("Steve");
        $user->name = "Steve";
        $user->nick = null;
        self::assertFalse($user->isDirty());
    }

    public function testWrongTypeThrows() : void{
        $user = $this->createUser("Steve");
        try{
            $this->assign($user, "coins", "many");
            self::fail("A string must not fit an int column");
        }catch(InvalidArgumentException){
            self::assertFalse($user->isDirty());
            self::assertSame(0, $user->coins);
        }
    }

    public function testPrimaryKeyAndUnknownPropertiesAreRejected() : void{
        $user = $this->createUser("Steve");
        try{
            $this->assign($user, "id", 5);
            self::fail("The primary key must not be changed");
        }catch(LogicException){
            self::assertSame(1, $user->id);
        }
        $this->expectException(LogicException::class);
        $this->assign($user, "missing", 1);
    }

    public function testDeleteDetachesTheEntity() : void{
        $user = $this->createUser("Steve");
        GeneratorRunner::await($user->delete());
        self::assertTrue($user->isDeleted());
        self::assertNull($this->dbValue(1, "name"));
        $this->expectException(LogicException::class);
        $this->assign($user, "coins", 1);
    }

    public function testRefreshDropsUnsavedChanges() : void{
        $user = $this->createUser("Steve");
        $user->coins = 7;
        GeneratorRunner::await($this->db->raw("UPDATE users SET nick = 'x' WHERE id = 1")->run());
        GeneratorRunner::await($user->refresh());
        self::assertFalse($user->isDirty());
        self::assertSame(0, $user->coins);
        self::assertSame("x", $user->nick);
        GeneratorRunner::await($this->db->flush());
        self::assertSame(0, $this->dbValue(1, "coins"));
    }

    public function testFindersAndWrapRows() : void{
        $this->createUser("a", 5);
        $this->createUser("b", 50);
        $this->createUser("c", 500);
        $repo = $this->db->entities(User::class);
        $u = $this->users;

        self::assertSame(["b", "c"], $this->names($this->many($repo->find($u->coins->gte(50)))));
        self::assertCount(3, $this->many($repo->all()));
        self::assertCount(1, $this->many($repo->find(null, 1)));
        $one = $this->one($repo->findOne($u->name->eq("c")));
        self::assertNotNull($one);
        self::assertSame(500, $one->coins);

        $rows = $this->rows($repo->query()->orderBy($u->coins->desc())->limit(2)->fetchAll());
        self::assertSame(["c", "b"], $this->names($repo->wrapRows($rows)));
    }

    public function testReloadingKeepsUnsavedChanges() : void{
        $user = $this->createUser("Steve");
        $user->coins = 9;
        self::assertSame($user, $this->one($this->db->entities(User::class)->findById(1)));
        self::assertSame(9, $user->coins);
        self::assertTrue($user->isDirty());
    }

    public function testTransactionEntitiesAreFlushedOnCommit() : void{
        $this->createUser("Steve");
        $leaked = GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
            $user = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $user);
            $user->coins = 42;
            return $user;
        }));
        self::assertInstanceOf(User::class, $leaked);
        self::assertSame(42, $this->dbValue(1, "coins"));
        $this->expectException(LogicException::class);
        $this->assign($leaked, "coins", 1);
    }

    public function testTransactionEntitiesAreRolledBack() : void{
        $this->createUser("Steve");
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
                $user = yield from $tx->entities(User::class)->findById(1);
                self::assertInstanceOf(User::class, $user);
                $user->coins = 42;
                yield from $user->save();
                throw new RuntimeException("abort");
            }));
            self::fail("The exception must reach the caller");
        }catch(RuntimeException){
            self::assertSame(0, $this->dbValue(1, "coins"));
        }
    }

    public function testCloseFlushesPendingChanges() : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        try{
            $db = Database::createDirect(DatabaseConfig::sqlite($file));
            GeneratorRunner::await($db->createMissing($this->users));
            $user = GeneratorRunner::await($db->entities(User::class)->create(static function(User $user) : void{
                $user->name = "Steve";
            }));
            self::assertInstanceOf(User::class, $user);
            $user->coins = 3;
            $db->close();

            $db = Database::createDirect(DatabaseConfig::sqlite($file));
            $row = GeneratorRunner::await($db->raw("SELECT coins FROM users WHERE id = 1")->fetchOne());
            self::assertSame(["coins" => 3], $row);
            $db->close();
        }finally{
            unlink($file);
        }
    }

    private function createUser(string $name, int $coins = 0) : User{
        $user = GeneratorRunner::await($this->db->entities(User::class)->create(
            static function(User $user) use ($name, $coins) : void{
                $user->name = $name;
                $user->coins = $coins;
            }
        ));
        self::assertInstanceOf(User::class, $user);
        return $user;
    }

    /** Assigns by name, so that invalid assignments can be tested without static analysis errors. */
    private function assign(User $user, string $name, mixed $value) : void{
        $user->__set($name, $value);
    }

    /** @param \Generator<mixed, mixed, mixed, User|null> $generator */
    private function one(\Generator $generator) : ?User{
        $user = GeneratorRunner::await($generator);
        return $user instanceof User ? $user : null;
    }

    /**
     * @param \Generator<mixed, mixed, mixed, list<User>> $generator
     *
     * @return list<User>
     */
    private function many(\Generator $generator) : array{
        $users = GeneratorRunner::await($generator);
        self::assertIsArray($users);
        $result = [];
        foreach($users as $user){
            self::assertInstanceOf(User::class, $user);
            $result[] = $user;
        }
        return $result;
    }

    /**
     * @param list<User> $users
     *
     * @return list<string>
     */
    private function names(array $users) : array{
        return array_map(static fn(User $user) : string => $user->name, $users);
    }

    /**
     * @param \Generator<mixed, mixed, mixed, list<ResultRow>> $generator
     *
     * @return list<ResultRow>
     */
    private function rows(\Generator $generator) : array{
        $rows = GeneratorRunner::await($generator);
        self::assertIsArray($rows);
        $result = [];
        foreach($rows as $row){
            self::assertInstanceOf(ResultRow::class, $row);
            $result[] = $row;
        }
        return $result;
    }

    private function dbValue(int $id, string $column) : mixed{
        $row = GeneratorRunner::await($this->db->raw("SELECT " . $column . " AS v FROM users WHERE id = ?", [$id])->fetchOne());
        return is_array($row) ? $row["v"] : null;
    }
}
