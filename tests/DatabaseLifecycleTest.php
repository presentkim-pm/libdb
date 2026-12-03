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
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\Sync;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\TestCase;

/** Deadlock detection and shutdown behavior of the executor and the transactions, in direct mode. */
final class DatabaseLifecycleTest extends TestCase{
    private Database $db;

    protected function setUp() : void{
        $this->db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        GeneratorRunner::await($this->db->raw("CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)")->run());
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testQueryOnTheDatabaseInsideATransactionBodyThrowsInsteadOfHanging() : void{
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
                yield from $tx->raw("INSERT INTO t (name) VALUES ('a')")->execute();
                yield from $this->db->raw("SELECT COUNT(*) FROM t")->fetchAll();
            }));
            self::fail("Expected a LogicException");
        }catch(LogicException $e){
            self::assertStringContainsString("Transaction", $e->getMessage());
        }
        //the body failed, so the transaction rolled back and the slot is free again
        self::assertSame(0, $this->rowCount());
        GeneratorRunner::await($this->db->raw("INSERT INTO t (name) VALUES ('b')")->execute());
        self::assertSame(1, $this->rowCount());
    }

    public function testNestedTransactionThrowsInsteadOfHanging() : void{
        $this->expectException(LogicException::class);
        GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
            yield from $this->db->transaction(function(Transaction $inner) : Generator{
                yield from [];
            });
        }));
    }

    public function testNestedTransactionThrowsEvenWhenAnotherConnectionIsFree() : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        try{
            $executor = new StepExecutor($file);
            $db = StepExecutor::database($executor);
            $inner = false;
            [$done, , $error] = GeneratorRunner::start($db->transaction(function(Transaction $tx) use ($db, &$inner) : Generator{
                yield from $db->transaction(function(Transaction $nested) use (&$inner) : Generator{
                    $inner = true;
                    yield from [];
                });
            }));
            $executor->drain([0, 1]);
            self::assertTrue($done());
            $e = $error();
            self::assertInstanceOf(LogicException::class, $e);
            self::assertStringContainsString("another transaction", $e->getMessage());
            self::assertFalse($inner);
            //both connections are free again
            self::assertTrue($executor->hasFreeSlot());
        }finally{
            @unlink($file);
        }
    }

    public function testBatchOnTheDatabaseInsideATransactionBodyThrows() : void{
        $this->expectException(LogicException::class);
        GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
            yield from $this->db->runBatch([]);
            yield from $this->db->raw("SELECT 1")->fetchAll();
        }));
    }

    public function testOtherCoroutinesMayWaitForTheTransaction() : void{
        $gate = new ManualPromise();
        [$txDone, , $txError] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            yield from $tx->raw("INSERT INTO t (name) VALUES ('a')")->execute();
            yield from $gate->wait();
        }));
        //not inside the body: this coroutine just queues until the transaction is done
        [$otherDone, $otherResult] = GeneratorRunner::start($this->db->raw("SELECT COUNT(*) AS c FROM t")->fetchOne());
        self::assertFalse($txDone());
        self::assertFalse($otherDone());
        $gate->resolve();
        self::assertTrue($txDone());
        self::assertNull($txError());
        self::assertTrue($otherDone());
        self::assertSame(["c" => 1], $otherResult());
    }

    public function testCloseFailsWorkThatWaitsForASlot() : void{
        $gate = new ManualPromise();
        [$txDone, , $txError] = GeneratorRunner::start($this->db->transaction(function(Transaction $tx) use ($gate) : Generator{
            yield from $gate->wait();
        }));
        [$waitingTxDone, , $waitingTxError] = GeneratorRunner::start(
            $this->db->transaction(function(Transaction $tx) : Generator{
                yield from [];
            })
        );
        [$queryDone, , $queryError] = GeneratorRunner::start($this->db->raw("SELECT 1")->fetchAll());
        self::assertFalse($waitingTxDone());
        self::assertFalse($queryDone());

        $this->db->close();

        self::assertTrue($waitingTxDone());
        self::assertInstanceOf(DatabaseClosedException::class, $waitingTxError());
        self::assertTrue($queryDone());
        $failure = $queryError();
        self::assertInstanceOf(DatabaseClosedException::class, $failure);
        self::assertStringContainsString("closed", $failure->getMessage());

        //the transaction that was running finds a closed database and ends with an error, without a fatal
        $gate->resolve();
        self::assertTrue($txDone());
        self::assertInstanceOf(DatabaseClosedException::class, $txError());
    }

    /**
     * Disable and enable in a plugin manager is close() and create() again: the second database starts clean and
     * finds what the first one saved. The static state of libdb (entity metadata, the weak maps of the entities) is
     * not tied to a database.
     */
    public function testAClosedDatabaseCanBeOpenedAgainOnTheSameFile() : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        try{
            $first = Database::createDirect(DatabaseConfig::sqlite($file));
            $users = $first->entities(User::class);
            Sync::run($users->createTable());
            $user = new User();
            $user->name = "Steve";
            $user->coins = 7;
            Sync::run($users->add($user));
            $user->coins = 8; // an unsent change: close() writes it
            $first->close();
            try{
                Sync::run($users->findById($user->id));
                self::fail("A closed database refuses work");
            }catch(DatabaseClosedException){
            }

            $second = Database::createDirect(DatabaseConfig::sqlite($file));
            $found = Sync::run($second->entities(User::class)->findOneBy(["name" => "Steve"]));
            self::assertNotNull($found);
            self::assertNotSame($user, $found, "the entity of the closed database is not shared");
            self::assertSame(8, $found->coins);
            $found->coins = 9;
            $second->close();
            $third = Database::createDirect(DatabaseConfig::sqlite($file));
            self::assertSame(9, Sync::run($third->entities(User::class)->findOneBy(["name" => "Steve"]))?->coins);
            $third->close();
        }finally{
            unlink($file);
        }
    }

    private function rowCount() : int{
        $row = GeneratorRunner::await($this->db->raw("SELECT COUNT(*) AS c FROM t")->fetchOne());
        self::assertIsArray($row);
        $count = $row["c"] ?? null;
        self::assertIsInt($count);
        return $count;
    }
}
