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

use DomainException;
use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\Account;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SOFe\AwaitGenerator\Await;
use SQLite3;

/**
 * The races and failure orders that reviewers reproduced (reviews of round 3), one step at a time with a
 * {@link GateExecutor}: a job runs, or fails, when the test says so. See entity-states.md for the transitions.
 */
final class EntityRaceTest extends TestCase{
    private string $file = "";
    private GateExecutor $gate;
    private Database $db;
    /** @var EntityRepository<User> */
    private EntityRepository $users;

    protected function tearDown() : void{
        if($this->file !== ""){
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
    }

    private function open(int $slots) : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        $this->file = $file;
        $this->gate = new GateExecutor($file, $slots);
        $this->db = GateExecutor::database($this->gate);
        $this->users = $this->db->entities(User::class);
        $this->settle($this->users->createTable());
        $this->settle($this->db->entities(Account::class)->createTable());
    }

    /** Runs the coroutine with every job of the gate, and returns its result. */
    private function settle(Generator $generator) : mixed{
        [$done, $result, $error] = GeneratorRunner::start($generator);
        for($i = 0; $i < 50 && !$done(); $i++){
            $this->gate->runAll();
        }
        self::assertTrue($done(), "the coroutine did not finish");
        $thrown = $error();
        if($thrown !== null){
            throw $thrown;
        }
        return $result();
    }

    private function user(string $name, int $coins = 0) : User{
        $user = new User();
        $user->name = $name;
        $user->coins = $coins;
        return $user;
    }

    private function added(string $name) : User{
        $user = $this->user($name);
        $this->settle($this->users->add($user));
        return $user;
    }

    private function sql(string $sql) : mixed{
        $db = new SQLite3($this->file);
        $db->busyTimeout(500);
        $value = $db->querySingle($sql);
        $db->close();
        return $value;
    }

    private function busy() : SqlException{
        return SqlException::fromSqlite("database is locked", "", 5);
    }

    // ---- H1: hand-offs ----

    public function testAFailingWaiterDoesNotReachTheCoroutineThatHandsOver() : void{
        $this->open(1);
        $u = $this->added("u1");
        $v = $this->added("v1");
        $log = tempnam(sys_get_temp_dir(), "log");
        self::assertNotFalse($log);
        $previous = ini_set("error_log", $log);
        try{
            $u->coins = 5;
            [$aDone, , $aError] = GeneratorRunner::start($this->users->save($u));
            Await::f2c(function() use ($v) : Generator{
                yield from $this->users->save($v);
                throw new DomainException("bug in B's own code");
            });
            $this->gate->run("UPDATE");
            self::assertTrue($aDone());
            self::assertNull($aError());
            self::assertStringContainsString("bug in B's own code", (string) file_get_contents($log));
        }finally{
            ini_set("error_log", $previous === false ? "" : $previous);
            unlink($log);
        }
        self::assertSame(5, $this->sql("SELECT coins FROM users WHERE id = 1"));
    }

    public function testAFailingEndWaiterDoesNotLeakTheTransactionSlot() : void{
        $this->open(1);
        $u = $this->added("u1");
        $log = tempnam(sys_get_temp_dir(), "log");
        self::assertNotFalse($log);
        $previous = ini_set("error_log", $log);
        try{
            $gate = new ManualPromise();
            [$done, $result, $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
                $t = yield from $tx->entities(User::class)->findById(1);
                self::assertInstanceOf(User::class, $t);
                $t->coins = 10;
                yield from $gate->wait();
                return "ok";
            }));
            $this->gate->runAll();
            // a quit handler: save() waits for the transaction, and the code after it fails
            Await::f2c(function() use ($u) : Generator{
                yield from $this->users->save($u);
                throw new DomainException("bug after save");
            });
            $gate->resolve();
            $this->gate->runAll();
            self::assertTrue($done());
            self::assertNull($error());
            self::assertSame("ok", $result());
            self::assertFalse($this->gate->reserved[0], "the slot is free again");
            self::assertStringContainsString("bug after save", (string) file_get_contents($log));
        }finally{
            ini_set("error_log", $previous === false ? "" : $previous);
            unlink($log);
        }
        self::assertSame(2, $this->settle($this->db->transaction(static function(Transaction $tx) : Generator{
            yield from [];
            return 2;
        })));
    }

    // ---- H2: a failed write of the database for an entity that a transaction took ----

    public function testAFailedFlushOfAnEntityThatATransactionTookDoesNotWriteItsValues() : void{
        $this->open(2);
        $u = $this->added("u1");
        $gate1 = new ManualPromise();
        $gate2 = new ManualPromise();
        [$txDone, , $txError] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate1, $gate2) : Generator{
            yield from $gate1->wait();
            $t = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $t);
            $t->coins = 100;
            yield from $gate2->wait();
            throw new RuntimeException("rollback");
        }));
        $this->gate->run("BEGIN");
        $u->coins = 50;
        [$flushDone, , $flushError] = GeneratorRunner::start($this->db->flush());
        $gate1->resolve();
        $this->gate->run("SELECT");
        // the flush of the database fails for a temporary reason while the transaction holds the entity
        $this->gate->run("UPDATE", $this->busy());
        self::assertTrue($flushDone());
        self::assertInstanceOf(EntityFlushException::class, $flushError());
        // a flush now must not take the transaction's value
        GeneratorRunner::start($this->db->flush());
        $this->gate->runAll();
        self::assertSame(0, $this->sql("SELECT coins FROM users WHERE id = 1"));
        $gate2->resolve();
        $this->gate->runAll();
        self::assertTrue($txDone());
        self::assertInstanceOf(RuntimeException::class, $txError());
        // the value of the failed flush is back in the queue of the database, the rolled back one is gone
        self::assertSame(50, $u->coins);
        $this->settle($this->db->flush());
        self::assertSame(50, $this->sql("SELECT coins FROM users WHERE id = 1"));
        self::assertSame(50, $u->coins);
    }

    // ---- H3: transactions see what the database queued ----

    public function testATransactionWaitsForTheInsertInFlightAndUsesTheObject() : void{
        $this->open(2);
        $accounts = $this->db->entities(Account::class);
        $a = new Account("p1");
        $accounts->persist($a);
        GeneratorRunner::start($this->db->flush());
        $seen = null;
        [$done, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use (&$seen) : Generator{
            $seen = yield from $tx->entities(Account::class)->findById("p1");
            self::assertInstanceOf(Account::class, $seen);
            $seen->balance = 500;
            throw new RuntimeException("rollback");
        }));
        self::assertFalse($this->gate->has("BEGIN"), "the transaction waits for the INSERT");
        $this->gate->runAll();
        self::assertTrue($done());
        self::assertInstanceOf(RuntimeException::class, $error());
        self::assertSame($a, $seen);
        self::assertSame(0, $a->balance, "the rollback is not ignored");
        $this->settle($this->db->flush());
        self::assertSame(0, $this->sql("SELECT balance FROM account"));
    }

    public function testFindOrCreateInATransactionFindsTheObjectOfTheJoinInTheSameTick() : void{
        $this->open(1);
        $accounts = $this->db->entities(Account::class);
        $joined = $this->settle($accounts->findOrCreate(["uuid" => "p1"]));
        self::assertInstanceOf(Account::class, $joined);
        $joined->balance = 5;
        $found = $this->settle($this->db->transaction(static function(Transaction $tx) : Generator{
            $account = yield from $tx->entities(Account::class)->findOrCreate(["uuid" => "p1"]);
            $account->balance += 100;
            return $account;
        }));
        self::assertSame($joined, $found);
        $joined->balance += 1;
        $this->settle($this->db->flush());
        self::assertSame(106, $this->sql("SELECT balance FROM account"));
        self::assertTrue($accounts->isPersisted($joined));
    }

    public function testATransactionRefusesAnEntityThatTheDatabaseQueuedAfterItBegan() : void{
        $this->open(1);
        $accounts = $this->db->entities(Account::class);
        $gate = new ManualPromise();
        [$done, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            yield from $gate->wait();
            return yield from $tx->entities(Account::class)->findById("q1");
        }));
        $this->gate->runAll();
        $accounts->persist(new Account("q1"));
        $gate->resolve();
        $this->gate->runAll();
        self::assertTrue($done());
        $thrown = $error();
        self::assertInstanceOf(LogicException::class, $thrown);
        self::assertStringContainsString("queued", $thrown->getMessage());
        $this->settle($this->db->flush());
        self::assertSame(1, $this->sql("SELECT COUNT(*) FROM account"));
    }

    // ---- M1 / M2: deleteBy and evict ----

    public function testDeleteByDetachesEvenWhenAnotherQueuedWriteFails() : void{
        $this->open(1);
        $a = $this->added("a");
        $this->users->persist($this->user("a", 5)); // rejected: UNIQUE
        $log = tempnam(sys_get_temp_dir(), "log");
        self::assertNotFalse($log);
        $previous = ini_set("error_log", $log);
        try{
            self::assertSame(1, $this->settle($this->users->deleteBy(["coins" => 0])));
            self::assertStringContainsString("libdb", (string) file_get_contents($log), "the other failure is not lost");
        }finally{
            ini_set("error_log", $previous === false ? "" : $previous);
            unlink($log);
        }
        self::assertSame(0, $this->sql("SELECT COUNT(*) FROM users"));
        self::assertFalse($this->users->isPersisted($a));
        $this->expectException(LogicException::class);
        $a->coins = 99;
    }

    public function testDeleteByAndEvictInATransactionAreUndoneByTheRollback() : void{
        $this->open(1);
        $u = $this->added("u1");
        $v = $this->added("v1");
        [, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($u) : Generator{
            try{
                $tx->entities(User::class)->evict($u);
                self::fail("evict must be refused inside a transaction");
            }catch(LogicException){
            }
            yield from $tx->entities(User::class)->deleteBy(["name" => "v1"]);
            throw new RuntimeException("rollback");
        }));
        $this->gate->runAll();
        self::assertInstanceOf(RuntimeException::class, $error());
        self::assertSame(1, $this->sql("SELECT COUNT(*) FROM users WHERE name = 'v1'"));
        $v->coins = 1;
        $found = $this->settle($this->users->findById(2));
        self::assertSame($v, $found);
        $this->settle($this->db->flush());
        self::assertSame(1, $this->sql("SELECT coins FROM users WHERE id = 2"));
    }

    public function testACommittedDeleteByInATransactionDetachesTheEntities() : void{
        $this->open(1);
        $v = $this->added("v1");
        $this->settle($this->db->transaction(static function(Transaction $tx) : Generator{
            yield from $tx->entities(User::class)->deleteBy(["name" => "v1"]);
        }));
        self::assertFalse($this->users->isPersisted($v));
        self::assertNull($this->settle($this->users->findById(1)));
    }

    // ---- M3 / L3: what a rollback restores ----

    public function testRollbackKeepsAnUnsavedInPlaceArrayChange() : void{
        $this->open(1);
        $u = $this->added("u1");
        $u->tags[] = "vip";
        [, , $error] = GeneratorRunner::start($this->db->transaction(static function(Transaction $tx) : Generator{
            $t = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $t);
            $t->coins = 7;
            throw new RuntimeException("rollback");
        }));
        $this->gate->runAll();
        self::assertInstanceOf(RuntimeException::class, $error());
        self::assertSame(["vip"], $u->tags);
        $this->settle($this->db->flush());
        self::assertSame('["vip"]', $this->sql("SELECT tags FROM users WHERE id = 1"));
        self::assertSame(0, $u->coins);
    }

    public function testRollbackKeepsAnArrayThatCannotBeEncoded() : void{
        $this->open(1);
        $u = $this->added("u1");
        $u->tags[] = "x";
        $this->settle($this->db->flush());
        [, , $error] = GeneratorRunner::start($this->db->transaction(static function(Transaction $tx) : Generator{
            $t = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $t);
            $t->tags[] = "\xff";
            throw new RuntimeException("rollback");
        }));
        $this->gate->runAll();
        self::assertInstanceOf(RuntimeException::class, $error());
        self::assertSame(["x"], $u->tags);
    }

    // ---- M4 / M5 ----

    public function testEvictWhileAnUpdateIsInFlightIsRefusedAndForcingReportsTheLostChange() : void{
        $this->open(1);
        $u = $this->added("u1");
        $u->coins = 50;
        [$done, , $error] = GeneratorRunner::start($this->db->flush());
        try{
            $this->users->evict($u);
            self::fail("A write is in flight");
        }catch(LogicException){
        }
        self::assertTrue($this->users->evict($u, force: true));
        $this->gate->run("UPDATE", $this->busy());
        self::assertTrue($done());
        $thrown = $error();
        self::assertInstanceOf(EntityFlushException::class, $thrown);
        self::assertSame([$u], $thrown->getDroppedEntities());
    }

    public function testSaveThrowsWhenTheInsertInFlightWasRejected() : void{
        $this->open(1);
        $this->added("dup");
        $b = $this->user("dup");
        $this->users->persist($b);
        [$tickDone, , $tickError] = GeneratorRunner::start($this->db->flush());
        [$saveDone, , $saveError] = GeneratorRunner::start($this->users->save($b));
        $this->gate->runAll();
        self::assertTrue($tickDone());
        self::assertInstanceOf(EntityFlushException::class, $tickError());
        self::assertTrue($saveDone());
        $thrown = $saveError();
        self::assertInstanceOf(EntityFlushException::class, $thrown);
        self::assertTrue($thrown->isUniqueViolation());
        self::assertFalse($this->users->isManaged($b));
    }

    // ---- M6 ----

    public function testRollbackOfARemoveDetachesTheObjectLoadedMeanwhile() : void{
        $this->open(2);
        $u = $this->added("u1");
        $gate = new ManualPromise();
        [$done, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($u, $gate) : Generator{
            yield from $tx->entities(User::class)->remove($u);
            yield from $gate->wait();
            throw new RuntimeException("rollback");
        }));
        $this->gate->run("BEGIN");
        $this->gate->run("DELETE");
        [$loadDone, $loaded] = GeneratorRunner::start($this->users->findById(1));
        $this->gate->run("SELECT");
        self::assertTrue($loadDone());
        $u2 = $loaded();
        self::assertInstanceOf(User::class, $u2);
        self::assertNotSame($u, $u2);
        $gate->resolve();
        $this->gate->runAll();
        self::assertTrue($done());
        self::assertInstanceOf(RuntimeException::class, $error());
        self::assertSame($u, $this->settle($this->users->findById(1)));
        $u->coins = 5;
        try{
            $u2->coins = 7;
            self::fail("The other object is detached");
        }catch(\Throwable $e){
            self::assertInstanceOf(LogicException::class, $e);
        }
        $this->settle($this->db->flush());
        self::assertSame(5, $this->sql("SELECT coins FROM users WHERE id = 1"));
    }

    // ---- L2 ----

    public function testAClosedDatabaseStaysClosedForTheEntitiesOfARolledBackTransaction() : void{
        $db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        $users = $db->entities(User::class);
        GeneratorRunner::await($users->createTable());
        $u = $this->user("u1");
        GeneratorRunner::await($users->add($u));
        $gate = new ManualPromise();
        GeneratorRunner::start($db->transaction(function(Transaction $tx) use ($gate) : Generator{
            $t = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $t);
            $t->coins = 3;
            yield from $gate->wait();
            return 1;
        }));
        $db->close();
        $gate->resolve();
        try{
            $u->coins = 1;
            self::fail("The database is closed");
        }catch(\Throwable $e){
            self::assertInstanceOf(DatabaseClosedException::class, $e);
        }
    }

    // ---- the rejoin race of the player data recipe ----

    public function testEvictAfterAQuickRejoinLeavesTheRejoinedObjectAlone() : void{
        $db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        $users = $db->entities(User::class);
        GeneratorRunner::await($users->createTable());
        $u = $this->user("steve");
        GeneratorRunner::await($users->add($u));
        $u->coins = 5;
        $save = $users->save($u); // the quit
        $rejoined = GeneratorRunner::await($users->findOrCreate(["name" => "steve"]));
        self::assertSame($u, $rejoined);
        GeneratorRunner::await($save);
        self::assertFalse($users->evict($u), "somebody uses it again");
        $u->coins = 6;
        self::assertTrue($users->isPersisted($u));
        GeneratorRunner::await($users->save($u));
        self::assertTrue($users->evict($u), "nobody handed it out since the last save");
        $db->close();
    }
}
