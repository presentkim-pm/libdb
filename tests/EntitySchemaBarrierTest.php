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
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\Account;
use kim\present\libdb\tests\dsl\User;
use PHPUnit\Framework\TestCase;

/**
 * `createTable()` and `addMissingColumns()` are barriers: finders and writes of the same entity class wait for them,
 * from any repository of the database, so that no "tables are ready" step is needed. Two worker slots stand for the
 * MySQL pool, where the statements of one coroutine can run on different connections.
 */
final class EntitySchemaBarrierTest extends TestCase{
    private string $file = "";
    private GateExecutor $gate;
    private Database $db;

    protected function setUp() : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        $this->file = $file;
        $this->gate = new GateExecutor($file, 2);
        $this->db = GateExecutor::database($this->gate);
    }

    protected function tearDown() : void{
        try{
            $this->gate->runAll();
            $this->db->close();
        }catch(\Throwable){
        }
        foreach(["", "-wal", "-shm"] as $suffix){
            if(file_exists($this->file . $suffix)){
                unlink($this->file . $suffix);
            }
        }
    }

    private function user(string $name) : User{
        $user = new User();
        $user->name = $name;
        return $user;
    }

    /** Runs every waiting job, again and again until the coroutine is done. */
    private function finish(Generator $generator) : mixed{
        [$done, $result, $error] = GeneratorRunner::start($generator);
        for($i = 0; $i < 50 && !$done(); $i++){
            $this->gate->runAll();
        }
        self::assertTrue($done());
        if($error() !== null){
            throw $error();
        }
        return $result();
    }

    /** @param \Closure() : bool $done */
    private function pump(\Closure $done) : void{
        for($i = 0; $i < 20 && !$done(); $i++){
            $this->gate->runAll();
        }
    }

    public function testAFinderWaitsForTheTableToBeCreated() : void{
        [$created] = GeneratorRunner::start($this->db->entities(User::class)->createTable());
        self::assertTrue($this->gate->has("CREATE TABLE"));
        $before = $this->gate->getWaitingCount();

        // another repository object of the same class, as another runner of the plugin would have
        [$found, $result] = GeneratorRunner::start($this->db->entities(User::class)->findBy(["name" => "a"]));
        [$counted] = GeneratorRunner::start($this->db->entities(User::class)->count());
        [$byId] = GeneratorRunner::start($this->db->entities(User::class)->findById(1));
        self::assertSame($before, $this->gate->getWaitingCount(), "nothing was sent before the table exists");
        self::assertFalse($found());

        $this->gate->runAll();
        self::assertTrue($created());
        self::assertTrue($found());
        self::assertTrue($counted());
        self::assertTrue($byId());
        self::assertSame([], $result());
    }

    public function testAWriteWaitsForTheTableToBeCreated() : void{
        $users = $this->db->entities(User::class);
        [$created] = GeneratorRunner::start($users->createTable());
        $user = $this->user("a");
        [$added, , $error] = GeneratorRunner::start($users->add($user));
        [$flushed] = GeneratorRunner::start($this->db->flush());
        self::assertFalse($this->gate->has("INSERT"), "the INSERT is not sent while the table is created");
        self::assertFalse($added());

        $this->pump($added);
        self::assertTrue($created());
        self::assertTrue($added());
        self::assertNull($error());
        self::assertTrue($flushed());
        self::assertSame(1, $user->id);
    }

    public function testTheTickFlushWaitsToo() : void{
        $users = $this->db->entities(User::class);
        [$created] = GeneratorRunner::start($users->createTable());
        $users->persist($this->user("a"));
        // what the end-of-tick flush does: it flushes the whole database
        [$flushed, , $error] = GeneratorRunner::start($this->db->flush());
        self::assertFalse($this->gate->has("INSERT"));
        $this->pump($flushed);
        self::assertTrue($created());
        self::assertTrue($flushed());
        self::assertNull($error());
        self::assertSame(1, $this->finish($users->count()));
    }

    public function testAFailedCreateFailsTheWaitingFinders() : void{
        $users = $this->db->entities(User::class);
        [$created, , $createError] = GeneratorRunner::start($users->createTable());
        [$found, , $foundError] = GeneratorRunner::start($users->findBy([]));
        [$added, , $addError] = GeneratorRunner::start($users->add($this->user("a")));

        $boom = SqlException::fromSqlite("disk I/O error", "CREATE TABLE", 10);
        $this->gate->run("CREATE TABLE", $boom);
        self::assertTrue($created());
        self::assertSame($boom, $createError());
        self::assertTrue($found());
        self::assertSame($boom, $foundError(), "the finder fails with the exception of the createTable()");
        self::assertTrue($added());
        self::assertSame($boom, $addError());
        self::assertFalse($this->gate->has("SELECT"));
        self::assertFalse($this->gate->has("INSERT"));
    }

    public function testTheFailureIsNotRemembered() : void{
        $users = $this->db->entities(User::class);
        [, , $createError] = GeneratorRunner::start($users->createTable());
        $this->gate->run("CREATE TABLE", SqlException::fromSqlite("disk I/O error", "CREATE TABLE", 10));
        self::assertNotNull($createError());

        // a second attempt creates the table, and the finders work afterwards
        $this->finish($users->createTable());
        self::assertSame([], $this->finish($users->findAll()));
    }

    public function testAnotherEntityClassIsNotBlocked() : void{
        $this->finish($this->db->entities(Account::class)->createTable());
        [$created] = GeneratorRunner::start($this->db->entities(User::class)->createTable());
        [$found, $result] = GeneratorRunner::start($this->db->entities(Account::class)->findAll());
        self::assertFalse($created());
        self::assertTrue($this->gate->has("SELECT"));
        $this->gate->run("SELECT");
        self::assertTrue($found());
        self::assertSame([], $result());
    }

    public function testAddMissingColumnsIsABarrier() : void{
        $users = $this->db->entities(User::class);
        $this->finish($users->createTable());
        $this->gate->runAll();
        $sqlite = new \SQLite3($this->file);
        $sqlite->exec("ALTER TABLE users DROP COLUMN nick");
        $sqlite->close();

        [$added, $columns] = GeneratorRunner::start($users->addMissingColumns());
        [$found, $result] = GeneratorRunner::start($this->db->entities(User::class)->findAll());
        self::assertFalse($found());
        $this->pump($found);
        self::assertTrue($added());
        self::assertSame(["nick"], $columns());
        self::assertTrue($found());
        self::assertSame([], $result());
    }

    public function testNothingWaitsWhenNoSchemaChangeIsRunning() : void{
        $users = $this->db->entities(User::class);
        $this->finish($users->createTable());
        [$found] = GeneratorRunner::start($users->findAll());
        self::assertTrue($this->gate->has("SELECT"), "the finder queries at once");
        $this->gate->runAll();
        self::assertTrue($found());
    }
}
