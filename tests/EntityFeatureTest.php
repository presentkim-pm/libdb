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

use DateTimeImmutable;
use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\entity\EntityContext;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\entity\EntityRowMissingException;
use kim\present\libdb\entity\StaleEntityException;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\Profile;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\tests\dsl\Wallet;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Entity features of round 3: revert, row checks, versions, counters, fresh reads, eager writes, DateTimeImmutable. */
#[Group("mysql")]
final class EntityFeatureTest extends TestCase{
    private Database $db;
    /** @var EntityRepository<User> */
    private EntityRepository $users;
    /** @var EntityRepository<Wallet> */
    private EntityRepository $wallets;

    protected function setUp() : void{
        $this->db = TestDatabase::open();
        $this->users = $this->db->entities(User::class);
        $this->wallets = $this->db->entities(Wallet::class);
        GeneratorRunner::await($this->users->createTable());
        GeneratorRunner::await($this->wallets->createTable());
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    private function user(string $name) : User{
        $user = new User();
        $user->name = $name;
        GeneratorRunner::await($this->users->add($user));
        return $user;
    }

    private function wallet(string $owner) : Wallet{
        $wallet = new Wallet();
        $wallet->owner = $owner;
        GeneratorRunner::await($this->wallets->add($wallet));
        return $wallet;
    }

    private function exec(string $sql) : void{
        GeneratorRunner::await($this->db->raw($sql)->run());
    }

    private function sqlCoins(int $id) : mixed{
        $row = GeneratorRunner::await($this->db->raw("SELECT coins FROM users WHERE id = ?", [$id])->fetchOne());
        return is_array($row) ? $row["coins"] : null;
    }

    // ---- revert / discardChanges / force evict ----

    public function testARejectedUpdateRestoresTheLastSavedValueAndIsReported() : void{
        $a = $this->user("a");
        $b = $this->user("b");
        $b->name = "a";
        try{
            GeneratorRunner::await($this->users->flush());
            self::fail("expected a flush exception");
        }catch(EntityFlushException $e){
            self::assertSame([$b], $e->getRevertedEntities());
            self::assertTrue($e->isUniqueViolation());
        }
        self::assertSame("b", $b->name);
        self::assertTrue($this->users->isManaged($b));
        $b->coins = 3;
        GeneratorRunner::await($this->users->flush());
        self::assertSame(3, $this->sqlCoins($b->id));
        self::assertNotSame($a, $b);
    }

    public function testDiscardChangesGoesBackToTheSavedValues() : void{
        $u = $this->user("a");
        $u->name = "changed";
        $u->tags[] = "x";
        $this->users->discardChanges($u);
        self::assertSame("a", $u->name);
        self::assertSame([], $u->tags);
        GeneratorRunner::await($this->users->flush());
        $row = GeneratorRunner::await($this->db->entities(User::class)->findById($u->id, true));
        self::assertSame($u, $row);
        self::assertSame("a", $row->name);
    }

    public function testEvictRefusesDirtyEntitiesUnlessForced() : void{
        $u = $this->user("a");
        $u->coins = 4;
        try{
            $this->users->evict($u);
            self::fail("expected LogicException");
        }catch(LogicException){
        }
        self::assertTrue($this->users->evict($u, true));
        self::assertFalse($this->users->isManaged($u));
        $again = GeneratorRunner::await($this->users->findById($u->id));
        self::assertInstanceOf(User::class, $again);
        self::assertSame(0, $again->coins);
    }

    public function testEvictOfACleanEntityThatWasNotHandedOutSucceeds() : void{
        $u = $this->user("a");
        self::assertTrue($this->users->evict($u));
        $found = GeneratorRunner::await($this->users->findById($u->id));
        self::assertInstanceOf(User::class, $found);
        self::assertNotSame($u, $found);
        self::assertSame($found, GeneratorRunner::await($this->users->findById($u->id)));
        self::assertFalse($this->users->evict($found), "a finder handed it out after the load");
        self::assertTrue($this->users->isManaged($found));
    }

    // ---- network #5: row missing ----

    public function testAnUpdateOfADeletedRowDetachesTheEntityAndReportsIt() : void{
        $u = $this->user("a");
        $this->exec("DELETE FROM users WHERE id = " . $u->id);
        $u->coins = 9;
        try{
            GeneratorRunner::await($this->users->flush());
            self::fail("expected EntityRowMissingException or flush exception");
        }catch(EntityFlushException $e){
            self::assertSame([$u], $e->getMissingEntities());
        }catch(EntityRowMissingException){
        }
        self::assertFalse($this->users->isManaged($u));
    }

    // ---- D1: eager writes ----

    public function testWritesTakeEffectWithoutAwaitingTheGenerator() : void{
        $u = $this->user("a");
        $this->users->remove($u);
        self::assertFalse($this->users->isManaged($u));
        GeneratorRunner::await($this->users->flush());
        self::assertNull(GeneratorRunner::await($this->users->findById($u->id, true)));

        $n = new User();
        $n->name = "n";
        $this->users->add($n);
        self::assertTrue($this->users->isManaged($n));
        self::assertFalse($this->users->isPersisted($n));
        GeneratorRunner::await($this->users->flush());
        self::assertTrue($this->users->isPersisted($n));
    }

    public function testSaveOfANewEntityPersistsIt() : void{
        $n = new User();
        $n->name = "n";
        GeneratorRunner::await($this->users->save($n));
        self::assertTrue($this->users->isPersisted($n));
        self::assertSame(1, GeneratorRunner::await($this->users->count(["name" => "n"])));
    }

    // ---- D5: version, counters, invalidate, fresh ----

    public function testAVersionedUpdateOfAChangedRowIsStale() : void{
        $w = $this->wallet("o");
        $this->exec("UPDATE wallets SET note = 'x', version = 5 WHERE owner = 'o'");
        $w->note = "mine";
        try{
            GeneratorRunner::await($this->wallets->flush());
            self::fail("expected StaleEntityException");
        }catch(StaleEntityException $e){
            self::assertSame($w, $e->getEntity());
        }
        self::assertSame("x", $w->note);
        self::assertSame(5, $w->version);
        $w->note = "again";
        GeneratorRunner::await($this->wallets->flush());
        self::assertSame(6, $w->version);
    }

    public function testAFailureOfTheBatchBeforeCommitIsThrownFromTransactionNotIntoTheBody() : void{
        $w = $this->wallet("o");
        $this->exec("UPDATE wallets SET note = 'x' WHERE owner = 'o'");
        $bodyEnded = false;
        $bodyCaught = null;
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use ($w, &$bodyEnded, &$bodyCaught) : Generator{
                try{
                    $found = yield from $tx->entities(Wallet::class)->findById("o");
                    self::assertSame($w, $found);
                    //someone else bumps the version after the transaction read the row
                    yield from $tx->raw("UPDATE wallets SET version = 9 WHERE owner = 'o'")->execute();
                    $w->note = "mine";
                }catch(\Throwable $e){
                    $bodyCaught = $e;
                }
                $bodyEnded = true;
            }));
            self::fail("expected StaleEntityException");
        }catch(StaleEntityException $e){
            self::assertSame($w, $e->getEntity());
        }
        //the body had finished and saw nothing; the transaction was rolled back
        self::assertTrue($bodyEnded);
        self::assertNull($bodyCaught);
        self::assertSame("x", $this->sqlNote("o"));
    }

    private function sqlNote(string $owner) : mixed{
        $row = GeneratorRunner::await($this->db->raw("SELECT note FROM wallets WHERE owner = ?", [$owner])->fetchOne());
        return is_array($row) ? $row["note"] : null;
    }

    public function testAnUpdateOfACounterWithAnUnknownOutcomeIsRevertedAndNotSentAgain() : void{
        $this->wallet("o");
        $flaky = new FlakyRunner($this->db);
        $context = new EntityContext($flaky, null, true);
        $repo = $context->repository(Wallet::class);
        $w = GeneratorRunner::await($repo->findById("o"));
        self::assertInstanceOf(Wallet::class, $w);
        $w->coins += 5;
        $singles = $flaky->singles;
        $flaky->failNext(new SqlException("lost connection", "", null, 2013, true, true));
        try{
            GeneratorRunner::await($context->flush());
            self::fail("expected the failure to be reported");
        }catch(EntityFlushException $e){
            //in memory the counter is back at the last saved value, and the cause says that the outcome is unknown
            self::assertSame([$w], $e->getRevertedEntities());
            $cause = $e->getPrevious();
            self::assertInstanceOf(SqlException::class, $cause);
            self::assertTrue($cause->isOutcomeUnknown());
        }
        self::assertSame(0, $w->coins);
        //the batch was tried once, and nothing was sent one by one afterwards: a counter delta is never repeated
        self::assertCount(1, $flaky->batches);
        self::assertSame($singles, $flaky->singles);
        self::assertFalse($context->hasPending());
    }

    public function testCountersSendDeltas() : void{
        $w = $this->wallet("o");
        $w->coins += 5;
        $this->exec("UPDATE wallets SET coins = coins + 10 WHERE owner = 'o'");
        GeneratorRunner::await($this->wallets->flush());
        $row = GeneratorRunner::await($this->wallets->findById("o", true));
        self::assertSame($w, $row);
        self::assertSame(15, $row->coins);
    }

    public function testInvalidateAndFreshReadTheRowAgainButKeepUnsavedChanges() : void{
        $u = $this->user("a");
        $this->exec("UPDATE users SET coins = 8, name = 'db' WHERE id = " . $u->id);
        self::assertSame(0, $u->coins);
        $u->name = "mine";
        $found = GeneratorRunner::await($this->users->findById($u->id, true));
        self::assertSame($u, $found);
        self::assertSame(8, $u->coins);
        self::assertSame("mine", $u->name);

        $this->exec("UPDATE users SET coins = 9 WHERE id = " . $u->id);
        $same = GeneratorRunner::await($this->users->findById($u->id));
        self::assertInstanceOf(User::class, $same);
        self::assertSame(8, $same->coins);
        $this->users->invalidate($u);
        $same = GeneratorRunner::await($this->users->findById($u->id));
        self::assertInstanceOf(User::class, $same);
        self::assertSame(9, $same->coins);
    }

    public function testATransactionFinderReadsTheRowAgain() : void{
        $u = $this->user("a");
        $this->exec("UPDATE users SET coins = 12 WHERE id = " . $u->id);
        $id = $u->id;
        GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use ($id, $u) : Generator{
            $t = yield from $tx->entities(User::class)->findById($id);
            self::assertSame($u, $t);
            self::assertSame(12, $u->coins);
        }));
    }

    // ---- D7 / DateTimeImmutable ----

    public function testCaseInsensitiveColumnsAndDateTimes() : void{
        $profiles = $this->db->entities(Profile::class);
        GeneratorRunner::await($profiles->createTable());
        $p = new Profile();
        $p->name = "Alice";
        $p->joined = new DateTimeImmutable("@1700000000");
        GeneratorRunner::await($profiles->add($p));
        $profiles->evict($p, true);
        $found = GeneratorRunner::await($profiles->findOneBy(["name" => "ALICE"]));
        self::assertInstanceOf(Profile::class, $found);
        self::assertSame(1700000000, $found->joined->getTimestamp());
        self::assertNull($found->lastSeen);
        $found->lastSeen = new DateTimeImmutable("@1700000001");
        GeneratorRunner::await($profiles->flush());
        $profiles->evict($found);
        $again = GeneratorRunner::await($profiles->findById($found->id));
        self::assertInstanceOf(Profile::class, $again);
        self::assertSame(1700000001, $again->lastSeen?->getTimestamp());
    }

    public function testWhereBuildsATypedQuery() : void{
        $this->user("a");
        $this->user("b");
        $query = $this->users->where($this->users->column("name")->eq("b"));
        self::assertSame(1, GeneratorRunner::await($query->count()));
        $one = GeneratorRunner::await($query->fetchOne());
        self::assertInstanceOf(User::class, $one);
        self::assertSame("b", $one->name);
    }
}
