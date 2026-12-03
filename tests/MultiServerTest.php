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
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\entity\StaleEntityException;
use kim\present\libdb\tests\dsl\Tally;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\tests\dsl\Users;
use kim\present\libdb\tests\dsl\Wallet;
use kim\present\libdb\Transaction;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The guarantees of docs/multi-server.md, shown with two independent {@link Database} instances ("server A" and
 * "server B") on one MySQL schema. Each has its own connection, identity map and flush queue, exactly as two servers
 * have. They share one PHP process, which is the difference to two real servers: see "What the tests prove" in
 * docs/multi-server.md. Runs on MySQL only (SQLite belongs to one server).
 */
#[Group("mysql")]
final class MultiServerTest extends TestCase{
    private Database $a;
    private Database $b;

    protected function setUp() : void{
        if(!TestDatabase::isMysql()){
            self::markTestSkipped("two servers need MySQL");
        }
        $this->a = TestDatabase::open();
        $this->b = TestDatabase::openFile("", false);
        foreach([User::class, Wallet::class, Tally::class] as $class){
            GeneratorRunner::await($this->a->entities($class)->createTable());
        }
        // B has its own identity map: it does not know the entities of A
        self::assertNotSame($this->a, $this->b);
    }

    protected function tearDown() : void{
        if(isset($this->a)){
            $this->a->close();
        }
        if(isset($this->b)){
            $this->b->close();
        }
    }

    /** @return EntityRepository<Wallet> */
    private function wallets(Database $server) : EntityRepository{
        return $server->entities(Wallet::class);
    }

    private function newWallet(string $owner) : Wallet{
        $wallet = new Wallet();
        $wallet->owner = $owner;
        GeneratorRunner::await($this->wallets($this->a)->add($wallet));
        return $wallet;
    }

    public function testTwoServersHoldTheSameRowAsTwoObjects() : void{
        $onA = $this->newWallet("o");
        $onB = GeneratorRunner::await($this->wallets($this->b)->findById("o"));
        self::assertInstanceOf(Wallet::class, $onB);
        self::assertNotSame($onA, $onB);
        self::assertSame("o", $onB->owner);
    }

    public function testAStaleVersionedWriteOfServerBIsRejectedAndBIsReloaded() : void{
        $onA = $this->newWallet("o");
        $onB = GeneratorRunner::await($this->wallets($this->b)->findById("o"));
        self::assertInstanceOf(Wallet::class, $onB);
        self::assertSame(0, $onB->version);

        // A writes first: version 0 -> 1
        $onA->note = "from A";
        GeneratorRunner::await($this->wallets($this->a)->flush());
        self::assertSame(1, $onA->version);

        // B still holds version 0 and writes a column of the same row
        $onB->note = "from B";
        try{
            GeneratorRunner::await($this->wallets($this->b)->flush());
            self::fail("expected StaleEntityException");
        }catch(StaleEntityException $e){
            self::assertSame($onB, $e->getEntity());
        }
        // B's change was dropped and B's object was reloaded with A's row
        self::assertSame("from A", $onB->note);
        self::assertSame(1, $onB->version);
        self::assertSame("from A", $this->sqlNote());

        // the documented recovery: apply the change again on the reloaded entity
        $onB->note = "from B, again";
        GeneratorRunner::await($this->wallets($this->b)->flush());
        self::assertSame(2, $onB->version);
        self::assertSame("from B, again", $this->sqlNote());
    }

    public function testTheStaleWriteOfServerBIsReportedByTheSaveToo() : void{
        $onA = $this->newWallet("o");
        $onB = GeneratorRunner::await($this->wallets($this->b)->findById("o"));
        self::assertInstanceOf(Wallet::class, $onB);
        $onA->note = "A";
        GeneratorRunner::await($this->wallets($this->a)->save($onA));
        $onB->note = "B";
        $this->expectException(StaleEntityException::class);
        GeneratorRunner::await($this->wallets($this->b)->save($onB));
    }

    private function sqlNote() : mixed{
        $row = GeneratorRunner::await($this->a->raw("SELECT note FROM wallets WHERE owner = 'o'")->fetchOne());
        return is_array($row) ? $row["note"] : null;
    }

    public function testCounterDeltasOfBothServersAddUp() : void{
        $tallies = $this->a->entities(Tally::class);
        $first = new Tally();
        $first->owner = "o";
        GeneratorRunner::await($tallies->add($first));
        $second = GeneratorRunner::await($this->b->entities(Tally::class)->findById("o"));
        self::assertInstanceOf(Tally::class, $second);
        self::assertNotSame($first, $second);

        // both hold points = 0 and change it before either flushes: 5 + 7, not "the last one wins"
        $first->points += 5;
        $second->points += 7;
        GeneratorRunner::await($this->a->entities(Tally::class)->flush());
        GeneratorRunner::await($this->b->entities(Tally::class)->flush());
        self::assertSame(12, $this->sqlPoints());

        // many rounds, interleaved: every delta counts
        $expected = 12;
        for($i = 1; $i <= 20; ++$i){
            $first->points += $i;
            $second->points -= 1;
            $expected += $i - 1;
            GeneratorRunner::await($this->b->entities(Tally::class)->flush());
            GeneratorRunner::await($this->a->entities(Tally::class)->flush());
        }
        self::assertSame($expected, $this->sqlPoints());

        // neither cached value is the total (each server only knows its own deltas), a fresh read is
        $fresh = GeneratorRunner::await($this->b->entities(Tally::class)->findById("o", true));
        self::assertSame($second, $fresh);
        self::assertSame($expected, $second->points);
    }

    private function sqlPoints() : int{
        $value = GeneratorRunner::await($this->a->raw("SELECT points FROM tallies WHERE owner = 'o'")->fetchValue());
        return is_numeric($value) ? (int) $value : -1;
    }

    public function testInvalidateAndFreshReadsSeeTheOtherServersWrite() : void{
        $onA = new User();
        $onA->name = "steve";
        $users = $this->a->entities(User::class);
        GeneratorRunner::await($users->add($onA));
        $usersB = $this->b->entities(User::class);
        $onB = GeneratorRunner::await($usersB->findById($onA->id));
        self::assertInstanceOf(User::class, $onB);
        self::assertSame(0, $onB->coins);

        $onA->coins = 50;
        GeneratorRunner::await($users->flush());

        // a plain finder answers from B's identity map: stale, by design
        $again = GeneratorRunner::await($usersB->findById($onA->id));
        self::assertSame($onB, $again);
        self::assertSame(0, $onB->coins);

        // findById(fresh: true) reads the row now
        $fresh = GeneratorRunner::await($usersB->findById($onA->id, fresh: true));
        self::assertSame($onB, $fresh);
        self::assertSame(50, $onB->coins);

        // invalidate(): the next finder that meets the entity reads the row again
        $onA->coins = 75;
        GeneratorRunner::await($users->flush());
        self::assertSame(50, $onB->coins);
        $usersB->invalidate($onB);
        $afterInvalidate = GeneratorRunner::await($usersB->findById($onA->id));
        self::assertSame($onB, $afterInvalidate);
        self::assertSame(75, $onB->coins);

        // invalidateAll() does the same for every loaded entity
        $onA->coins = 80;
        GeneratorRunner::await($users->flush());
        $usersB->invalidateAll();
        $found = GeneratorRunner::await($usersB->findBy(["name" => "steve"]));
        self::assertSame([$onB], $found);
        self::assertSame(80, $onB->coins);

        // refresh() reloads and drops unsent changes
        $onA->coins = 90;
        GeneratorRunner::await($users->flush());
        $onB->coins = 1;
        GeneratorRunner::await($usersB->refresh($onB));
        self::assertSame(90, $onB->coins);
    }

    public function testFindOrCreateRacingOnAUniqueIndexOneServerLosesAndRecovers() : void{
        $usersA = $this->a->entities(User::class);
        $usersB = $this->b->entities(User::class);
        // both find nothing, so both queue an INSERT of the same unique name
        $mine = GeneratorRunner::await($usersA->findOrCreate(["name" => "alex"]));
        $theirs = GeneratorRunner::await($usersB->findOrCreate(["name" => "alex"]));
        self::assertInstanceOf(User::class, $mine);
        self::assertInstanceOf(User::class, $theirs);
        self::assertNotSame($mine, $theirs);

        // A is first
        GeneratorRunner::await($usersA->save($mine));
        self::assertTrue($usersA->isPersisted($mine));

        // B's INSERT hits the unique index. The recovery of docs/multi-server.md:
        $recovered = null;
        try{
            GeneratorRunner::await($usersB->save($theirs));
            self::fail("expected a unique violation");
        }catch(EntityFlushException $e){
            self::assertTrue($e->isUniqueViolation());
            // the entity of the loser is a plain object again, not stored and not managed
            self::assertFalse($usersB->isManaged($theirs));
            $recovered = GeneratorRunner::await($usersB->findOneBy(["name" => "alex"]));
        }
        self::assertInstanceOf(User::class, $recovered);
        self::assertSame($mine->id, $recovered->id);
        self::assertNotSame($theirs, $recovered);
        self::assertSame(1, GeneratorRunner::await($usersB->count(["name" => "alex"])));
    }

    public function testATransactionFinderSeesTheOtherServersCommittedRow() : void{
        $usersA = $this->a->entities(User::class);
        $usersB = $this->b->entities(User::class);
        $onA = new User();
        $onA->name = "kim";
        GeneratorRunner::await($usersA->add($onA));
        $onB = GeneratorRunner::await($usersB->findById($onA->id));
        self::assertInstanceOf(User::class, $onB);

        $onA->coins = 33;
        GeneratorRunner::await($usersA->flush());
        self::assertSame(0, $onB->coins); // B's cache is stale

        // an entity finder in a transaction reads with FOR UPDATE and merges the committed row
        $seen = GeneratorRunner::await($this->b->transaction(function(Transaction $tx) use ($onA, $onB) : Generator{
            $row = yield from $tx->entities(User::class)->findById($onA->id);
            self::assertSame($onB, $row);
            return $row->coins;
        }));
        self::assertSame(33, $seen);

        // a row that only A inserted is found by B's transaction finder
        $other = new User();
        $other->name = "new";
        GeneratorRunner::await($usersA->add($other));
        $found = GeneratorRunner::await($this->b->transaction(function(Transaction $tx) : Generator{
            return yield from $tx->entities(User::class)->findOneBy(["name" => "new"]);
        }));
        self::assertInstanceOf(User::class, $found);
        self::assertSame($other->id, $found->id);

        // and the DSL select with forUpdate() reads the committed value
        $table = new Users();
        $coins = GeneratorRunner::await($this->b->transaction(function(Transaction $tx) use ($table, $onA) : Generator{
            return yield from $tx->select($table, $table->coins)->where($table->id->eq($onA->id))->forUpdate()->fetchValue();
        }));
        self::assertSame(33, $coins);
    }
}
