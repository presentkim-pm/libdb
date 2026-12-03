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
use Closure;
use kim\present\libdb\entity\FlushScheduler;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\entity\EntityContext;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\TestCase;
use SOFe\AwaitGenerator\Await;
use SQLite3;
use Throwable;

/**
 * Transactions that overlap with flushes of the database, misuse of the database from inside a transaction body, and
 * the retry rules of failed flushes. They run on one SQLite worker, where a flush can be queued behind the slot that a
 * transaction reserved.
 */
final class EntityConcurrencyTest extends TestCase{
    private Database $db;
    /** @var EntityRepository<User> */
    private EntityRepository $users;
    private string $file;

    protected function setUp() : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        $this->file = $file;
        $this->db = Database::createDirect(DatabaseConfig::sqlite($file));
        $this->users = $this->db->entities(User::class);
        GeneratorRunner::await($this->users->createTable());
    }

    protected function tearDown() : void{
        $this->db->close();
        foreach(["", "-wal", "-shm"] as $suffix){
            if(file_exists($this->file . $suffix)){
                unlink($this->file . $suffix);
            }
        }
    }

    // ---- the database used from the body of a transaction ----

    public function testTheDatabaseRepositoryInTheBodyThrowsInsteadOfWaitingForAFlush() : void{
        $user = $this->addedUser("u1");
        $gate = new ManualPromise();
        [$done, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            yield from $gate->wait();
            // a miss on the database repository: it would wait for the flush, which waits for this transaction
            yield from $this->users->findById(999);
            return 1;
        }));
        $user->coins = 50;
        [$flushDone, , $flushError] = GeneratorRunner::start($this->db->flush());
        self::assertFalse($flushDone(), "the flush is queued behind the slot of the transaction");

        $gate->resolve();
        self::assertTrue($done());
        $thrown = $error();
        self::assertInstanceOf(LogicException::class, $thrown);
        self::assertStringContainsString("Transaction", $thrown->getMessage());
        self::assertTrue($flushDone());
        self::assertNull($flushError());
        self::assertSame(50, $this->coinsInDatabase(1));
    }

    public function testAFlushOrAnotherRepositoryCallInTheBodyThrowsAtTheEntryPoint() : void{
        $this->addedUser("u1");
        foreach(["flush", "findBy", "count", "findAll"] as $name){
            $this->users->persist($this->newUser("p-" . $name));
            try{
                GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use ($name) : Generator{
                    yield from $this->misuse($name);
                    return 1;
                }));
                self::fail($name . " must be rejected inside the body");
            }catch(LogicException $e){
                self::assertStringContainsString("Transaction", $e->getMessage(), $name);
            }
        }
        // nothing that was rejected cost the queued entities their INSERT
        GeneratorRunner::await($this->db->flush());
        self::assertSame(5, $this->rows("SELECT COUNT(*) FROM users"));
    }

    public function testAGuardErrorDoesNotDropTheQueuedInsertsOrStickTheUpdates() : void{
        $user = $this->addedUser("u1");
        $pending = $this->newUser("pending");
        $this->users->persist($pending);
        $user->coins = 7;
        $gate = new ManualPromise();
        [$done, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            yield from $gate->wait();
            yield from $this->users->findById(999);
            return 1;
        }));
        $gate->resolve();
        self::assertTrue($done());
        self::assertInstanceOf(LogicException::class, $error());

        GeneratorRunner::await($this->db->flush());
        self::assertTrue($this->users->isPersisted($pending));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM users WHERE name = 'pending'"));
        self::assertSame(7, $this->coinsInDatabase(1));
    }

    public function testAnInternalErrorOfTheBatchIsNeverAPermanentWriteFailure() : void{
        $flaky = new FlakyRunner($this->db);
        $delays = new DelayLog();
        $context = new EntityContext($flaky, null, true, onRetry: $delays->add(...));
        $repo = $context->repository(User::class);
        $loaded = $this->addedUser("u1");
        $found = GeneratorRunner::await($repo->findById(1));
        self::assertInstanceOf(User::class, $found);
        self::assertSame($loaded->name, $found->name);
        $found->coins = 3;
        $fresh = $this->newUser("fresh");
        $repo->persist($fresh);

        $flaky->failNext(new LogicException("something inside libdb went wrong"));
        try{
            GeneratorRunner::await($context->flush());
            self::fail("The failure must be reported");
        }catch(EntityFlushException $e){
            self::assertSame([], $e->describeDropped());
            self::assertSame([], $e->getRevertedEntities());
            self::assertCount(2, $e->describeQueued());
        }
        self::assertSame([20], $delays->delays);
        GeneratorRunner::await($context->flush());
        self::assertSame(3, $this->coinsInDatabase(1));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM users WHERE name = 'fresh'"));
    }

    // ---- a transaction takes an entity whose flush is on its way ----

    public function testACommittedTransactionIsNotOverwrittenByTheFlushQueuedBeforeIt() : void{
        $user = $this->addedUser("u1");
        $gate = new ManualPromise();
        [$done, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            yield from $gate->wait();
            $inTx = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $inTx);
            $inTx->coins = 100;
            return 1;
        }));
        $user->coins = 50;
        [$flushDone, , $flushError] = GeneratorRunner::start($this->db->flush());
        self::assertFalse($flushDone());
        $gate->resolve();
        self::assertTrue($done());
        self::assertNull($error());
        self::assertTrue($flushDone());
        self::assertNull($flushError());

        // the older UPDATE ran after the transaction: the current value is written again by the next flush
        self::assertSame(100, $user->coins);
        GeneratorRunner::await($this->db->flush());
        self::assertSame(100, $this->coinsInDatabase(1));
        self::assertSame(100, $user->coins);
    }

    public function testARolledBackTransactionAfterAQueuedFlushKeepsTheFlushedValue() : void{
        $user = $this->addedUser("u1");
        $gate = new ManualPromise();
        [$done] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            yield from $gate->wait();
            $inTx = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $inTx);
            $inTx->coins = 100;
            throw new \RuntimeException("nope");
        }));
        $user->coins = 50;
        GeneratorRunner::start($this->db->flush());
        $gate->resolve();
        self::assertTrue($done());
        GeneratorRunner::await($this->db->flush());
        self::assertSame(50, $user->coins);
        self::assertSame(50, $this->coinsInDatabase(1));
    }

    // ---- changes by other code while a transaction uses an entity ----

    public function testSaveOfAnEntityOfARunningTransactionWaitsForIt() : void{
        $user = $this->addedUser("u1");
        $gate = new ManualPromise();
        [$done, , $error] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            $inTx = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $inTx);
            $inTx->coins = 10;
            yield from $gate->wait();
            return 1;
        }));
        $user->nick = "outside";
        [$saveDone, , $saveError] = GeneratorRunner::start($this->users->save($user));
        self::assertFalse($saveDone(), "save() waits for the transaction");
        self::assertNull($saveError());

        $gate->resolve();
        self::assertTrue($done());
        self::assertNull($error());
        self::assertTrue($saveDone());
        self::assertNull($saveError());
        // the change made outside went into the transaction and was committed with it
        self::assertSame(10, $this->coinsInDatabase(1));
        self::assertSame("outside", $this->scalar("SELECT nick FROM users WHERE id = 1"));
    }

    public function testSaveFromTheBodyOfATransactionThatUsesTheEntityThrows() : void{
        $user = $this->addedUser("u1");
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use ($user) : Generator{
                $inTx = yield from $tx->entities(User::class)->findById(1);
                self::assertSame($user, $inTx);
                // it would wait for this transaction to end, and this transaction waits for it
                yield from $this->users->save($user);
                return 1;
            }));
            self::fail("save() on the database repository inside the body must be rejected");
        }catch(LogicException $e){
            self::assertStringContainsString("Transaction", $e->getMessage());
        }
        // and the entity is usable afterwards
        $user->coins = 2;
        GeneratorRunner::await($this->users->save($user));
        self::assertSame(2, $this->coinsInDatabase(1));
    }

    public function testAChangeMadeOutsideWhileATransactionUsesTheEntityIsUndoneByItsRollback() : void{
        $user = $this->addedUser("u1");
        $gate = new ManualPromise();
        [$done] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            $inTx = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $inTx);
            $inTx->coins = 10;
            yield from $gate->wait();
            throw new \RuntimeException("nope");
        }));
        $user->nick = "outside";
        $gate->resolve();
        self::assertTrue($done());
        // documented: while a transaction uses an entity, changes of other code belong to the transaction
        self::assertNull($user->nick);
        self::assertSame(0, $user->coins);
    }

    // ---- failed saves ----

    public function testSaveKeepsTheEntityQueuedOnATemporaryFailureAndSaysSo() : void{
        $flaky = new FlakyRunner($this->db);
        $context = new EntityContext($flaky, null, true, onRetry: (new DelayLog())->add(...));
        $repo = $context->repository(User::class);
        $user = $this->newUser("steve");
        $flaky->failNext(SqlException::fromSqlite("database is locked", "", 5));
        try{
            GeneratorRunner::await($repo->add($user));
            self::fail("The failure must be reported");
        }catch(EntityFlushException $e){
            self::assertCount(1, $e->describeQueued());
            self::assertSame([], $e->describeDropped());
            self::assertStringContainsString("retried", $e->getMessage());
        }
        self::assertSame(0, $flaky->singles, "the statement is not split into separate waits for the lock");
        self::assertCount(1, $flaky->batches);
        self::assertTrue($context->hasPending());

        GeneratorRunner::await($context->flush());
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM users WHERE name = 'steve'"));
        self::assertTrue($repo->isPersisted($user));
    }

    // ---- when the next flush runs ----

    public function testAChangeSchedulesOneTaskWithADelayOfZeroTicksAndEveryChangeBeforeItRunsSharesIt() : void{
        // the contract of the docs ("tick flush"): a task with a delay of 0 ticks, which PocketMine runs at the start of the
        // next tick; whatever changes before it runs is part of the same flush
        $log = new class(){
            /** @var list<int> */
            public array $delays = [];
            /** @var list<Closure() : void> */
            public array $tasks = [];
            public int $flushes = 0;
        };
        $scheduler = new FlushScheduler(
            static function(int $ticks, Closure $run) use ($log) : Closure{
                $log->delays[] = $ticks;
                $log->tasks[] = $run;
                return static function() : void{
                };
            },
            static function() use ($log) : void{
                ++$log->flushes;
            },
            static fn() : float => 1000.0,
            static fn() : bool => false
        );
        $scheduler->requestSoon();
        $scheduler->requestSoon();
        $scheduler->requestSoon();
        self::assertSame([0], $log->delays, "three changes before the task runs are one task, scheduled with a delay of 0");
        self::assertSame(0, $log->flushes, "nothing is sent at the moment of the change");
        $log->tasks[0]();
        self::assertSame(1, $log->flushes);
        $scheduler->requestSoon();
        self::assertSame([0, 0], $log->delays, "a change after the flush schedules the next one");
    }

    public function testANewChangeDuringTheBackoffBringsTheFlushForwardButNotToTheNextTick() : void{
        $clock = new FakeClock();
        $scheduler = $clock->scheduler();
        $scheduler->requestSoon();
        $clock->advanceTicks(1);
        self::assertSame(1, $clock->flushes);

        // the flush failed: the retry waits 100 ticks
        $clock->backingOff = true;
        $scheduler->retryAfter(100);
        $clock->advanceTicks(5);
        // a change arrives: it must not wait the 100 ticks, nor hit the database again at once
        $scheduler->requestSoon();
        $clock->advanceTicks(10);
        self::assertSame(1, $clock->flushes);
        $clock->advanceTicks(5);
        self::assertSame(2, $clock->flushes, "one second after the failure");

        // while it fails, any number of changes still means one attempt per second at most
        $scheduler->retryAfter(40);
        for($tick = 0; $tick < 19; ++$tick){
            $scheduler->requestSoon();
            $clock->advanceTicks(1);
        }
        self::assertSame(2, $clock->flushes);
        $clock->advanceTicks(1);
        self::assertSame(3, $clock->flushes);

        // once the database works again, a change goes out on the next tick
        $clock->backingOff = false;
        $scheduler->requestSoon();
        $clock->advanceTicks(1);
        self::assertSame(4, $clock->flushes);
    }

    public function testTheRetryAfterAFailureReplacesAFlushThatWasScheduledBeforeIt() : void{
        $clock = new FakeClock();
        $clock->backingOff = true;
        $scheduler = $clock->scheduler();
        $scheduler->requestSoon();
        $scheduler->retryAfter(20);
        $clock->advanceTicks(19);
        self::assertSame(0, $clock->flushes);
        $clock->advanceTicks(1);
        self::assertSame(1, $clock->flushes);
    }

    // ---- helpers ----

    /**
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    private function misuse(string $call) : Generator{
        return match($call){
            "flush" => $this->db->flush(),
            "findBy" => $this->users->findBy(["name" => "nobody"]),
            "count" => $this->users->count(),
            default => $this->users->findAll()
        };
    }

    private function newUser(string $name) : User{
        $user = new User();
        $user->name = $name;
        return $user;
    }

    private function addedUser(string $name) : User{
        $user = $this->newUser($name);
        GeneratorRunner::await($this->users->add($user));
        return $user;
    }

    private function coinsInDatabase(int $id) : int{
        $value = $this->scalar("SELECT coins FROM users WHERE id = " . $id);
        self::assertIsInt($value);
        return $value;
    }

    private function rows(string $sql) : int{
        $value = $this->scalar($sql);
        self::assertIsInt($value);
        return $value;
    }

    private function scalar(string $sql) : mixed{
        $connection = new SQLite3($this->file);
        try{
            return $connection->querySingle($sql);
        }finally{
            $connection->close();
        }
    }
}
