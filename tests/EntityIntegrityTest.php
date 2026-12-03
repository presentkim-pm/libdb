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
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\entity\EntityContext;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityMetadata;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\Account;
use kim\present\libdb\tests\dsl\Note;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;

/**
 * Failures, races between writes and reads, transactions and the API edge of the entity layer, on SQLite. Races are
 * reproduced with a {@link StepExecutor}, which behaves like a MySQL pool whose workers run at their own pace.
 */
final class EntityIntegrityTest extends TestCase{
    private Database $db;
    /** @var EntityRepository<User> */
    private EntityRepository $users;
    /** @var list<string> */
    private array $files = [];

    protected function setUp() : void{
        $this->db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        $this->users = $this->db->entities(User::class);
        GeneratorRunner::await($this->users->createTable());
    }

    protected function tearDown() : void{
        $this->db->close();
        foreach($this->files as $file){
            foreach(["", "-wal", "-shm"] as $suffix){
                if(file_exists($file . $suffix)){
                    unlink($file . $suffix);
                }
            }
        }
    }

    // ---- reads wait for writes that are on their way ----

    public function testFindersWaitForTheInsertInFlight() : void{
        [$executor, $db] = $this->stepped();
        $repo = $db->entities(User::class);
        $user = $this->newUser("Steve");
        $repo->persist($user);
        [, $flushed] = GeneratorRunner::start($db->flush());
        [$findDone, $found] = GeneratorRunner::start($repo->findOneBy(["name" => "Steve"]));
        [$countDone, $count] = GeneratorRunner::start($repo->count(["name" => "Steve"]));

        // the worker that has nothing to do runs first: the read must not have been sent behind the INSERT's back
        $executor->drain([1, 0]);
        self::assertNull($flushed());
        self::assertTrue($findDone());
        self::assertSame($user, $found());
        self::assertTrue($countDone());
        self::assertSame(1, $count());
        $db->close();
    }

    public function testTheQueryOfARepositorySeesQueuedEntities() : void{
        $this->users->persist($this->newUser("Steve"));
        $rows = GeneratorRunner::await($this->users->where($this->users->column("name")->eq("Steve"))->fetchAll());
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
    }

    public function testRefreshWaitsForTheUpdateInFlight() : void{
        [$executor, $db] = $this->stepped();
        $repo = $db->entities(User::class);
        $user = $this->newUser("Steve");
        GeneratorRunner::start($repo->add($user));
        $executor->drain([0, 1]);
        $user->coins = 100;
        GeneratorRunner::start($db->flush());
        [$done, , $error] = GeneratorRunner::start($repo->refresh($user));
        $executor->drain([1, 0]);

        self::assertTrue($done());
        self::assertNull($error());
        self::assertSame(100, $user->coins);
        [$rowDone, $row] = GeneratorRunner::start($db->raw("SELECT coins FROM users WHERE id = 1")->fetchOne());
        $executor->drain([0, 1]);
        self::assertTrue($rowDone());
        self::assertSame(["coins" => 100], $row());
        $db->close();
    }

    public function testSaveAndRemoveWaitForTheInsertInFlight() : void{
        [$executor, $db] = $this->stepped();
        $repo = $db->entities(User::class);
        $saved = $this->newUser("Saved");
        $removed = $this->newUser("Removed");
        $repo->persist($saved);
        $repo->persist($removed);
        GeneratorRunner::start($db->flush());
        // changed while the INSERT is on its way: must be written by the save
        $saved->coins = 5;
        [$saveDone, , $saveError] = GeneratorRunner::start($repo->save($saved));
        [$removeDone, , $removeError] = GeneratorRunner::start($repo->remove($removed));
        $executor->drain([0, 1]);

        self::assertTrue($saveDone());
        self::assertNull($saveError());
        self::assertTrue($removeDone());
        self::assertNull($removeError());
        [$rowsDone, $rows] = GeneratorRunner::start($db->raw("SELECT name, coins FROM users")->fetchAll());
        $executor->drain([0, 1]);
        self::assertTrue($rowsDone());
        self::assertSame([["name" => "Saved", "coins" => 5]], $rows());
        self::assertFalse($repo->isPersisted($removed));
        self::assertTrue($repo->isPersisted($saved));
        $db->close();
    }

    public function testAnObjectIsNotLoadedTwiceWhileItsRowIsBeingInserted() : void{
        [$executor, $db] = $this->stepped();
        $repo = $db->entities(Account::class);
        GeneratorRunner::start($repo->createTable());
        $executor->drain([0, 1]);
        $account = new Account("abc");
        $repo->persist($account);
        GeneratorRunner::start($db->flush());
        // the INSERT ran and is visible, but its result did not arrive yet
        $executor->step(0);
        // a query that does not wait for the writes, as one of another part of the plugin could be
        $context = (new ReflectionProperty(Database::class, "entityContext"))->getValue($db);
        self::assertInstanceOf(EntityContext::class, $context);
        $store = $context->storeOf(Account::class);
        [$queryDone, $result] = GeneratorRunner::start($db->run($store->query()->compile()));
        $executor->step(1);
        $executor->deliver(1);
        self::assertTrue($queryDone());
        $fetched = $result();
        self::assertInstanceOf(QueryResult::class, $fetched);
        self::assertSame([$account], $store->hydrate($fetched->rows, false));
        $executor->drain([0, 1]);
        [$foundDone, $found] = GeneratorRunner::start($repo->findById("abc"));
        $executor->drain([0, 1]);
        self::assertTrue($foundDone());
        self::assertSame($account, $found());
        $db->close();
    }

    // ---- failed flushes ----

    public function testATemporaryFailureQueuesInsertsAgainWithGrowingDelay() : void{
        $flaky = new FlakyRunner($this->db);
        $delays = new DelayLog();
        $context = new EntityContext($flaky, null, true, onRetry: $delays->add(...));
        $repo = $context->repository(User::class);
        $users = [$this->newUser("a"), $this->newUser("b"), $this->newUser("c")];
        foreach($users as $user){
            $repo->persist($user);
        }
        $flaky->failNext($this->busy());
        $flaky->failNext($this->busy());
        try{
            GeneratorRunner::await($context->flush());
            self::fail("The failure must be reported");
        }catch(EntityFlushException $e){
            self::assertSame([], $e->describeDropped());
            self::assertCount(3, $e->describeQueued());
            self::assertStringContainsString("a", $e->describeQueued()[0]);
        }
        // the whole batch is queued again, not split into one statement per entity that waits for the lock each
        self::assertSame(0, $flaky->singles);
        self::assertSame([20], $delays->delays);
        self::assertTrue($context->hasPending());

        $this->expectFlushFailure($context);
        self::assertSame([20, 40], $delays->delays);

        GeneratorRunner::await($context->flush());
        self::assertSame([1, 2, 3], array_map(static fn(User $user) : int => $user->id, $users));
        self::assertSame(3, GeneratorRunner::await($this->users->count()));
        self::assertFalse($context->hasPending());
    }

    public function testATemporaryFailureKeepsChangesAndRetriesThem() : void{
        $user = $this->addedUser("Steve");
        $flaky = new FlakyRunner($this->db);
        $delays = new DelayLog();
        $context = new EntityContext($flaky, null, true, onRetry: $delays->add(...));
        $repo = $context->repository(User::class);
        $loaded = GeneratorRunner::await($repo->findById(1));
        self::assertInstanceOf(User::class, $loaded);
        $loaded->coins = 9;
        $flaky->failNext($this->busy());
        $this->expectFlushFailure($context);
        self::assertSame([20], $delays->delays);
        self::assertSame(0, $flaky->singles - 1, "only the findById query ran on its own");
        self::assertSame(0, $this->row(1)["coins"]);

        GeneratorRunner::await($context->flush());
        self::assertSame(9, $this->row(1)["coins"]);
        self::assertSame(9, $loaded->coins);
        self::assertNotSame($user, $loaded);
    }

    public function testAnInsertWithUnknownOutcomeIsDroppedAndReported() : void{
        $flaky = new FlakyRunner($this->db);
        $context = new EntityContext($flaky, null, true);
        $repo = $context->repository(User::class);
        $user = $this->newUser("Steve");
        $repo->persist($user);
        $flaky->failNext(new SqlException("lost connection", "", null, 2013, true, true));
        try{
            GeneratorRunner::await($context->flush());
            self::fail("The failure must be reported");
        }catch(EntityFlushException $e){
            self::assertCount(1, $e->describeDropped());
            self::assertStringContainsString("may have been inserted", $e->describeDropped()[0]);
            self::assertSame([], $e->describeQueued());
        }
        self::assertFalse($context->hasPending());
        // nothing is retried behind the caller's back, and the object can be persisted again
        $repo->persist($user);
        self::assertTrue($context->hasPending());
    }

    public function testARejectedUpdateIsRevertedAndNeverBlocksLaterFlushes() : void{
        $this->addedUser("a");
        $this->addedUser("b");
        $counter = new CountingRunner($this->db);
        $context = new EntityContext($counter, null, true);
        $repo = $context->repository(User::class);
        $second = GeneratorRunner::await($repo->findById(2));
        self::assertInstanceOf(User::class, $second);
        $second->name = "a";
        $second->coins = 9;
        try{
            GeneratorRunner::await($context->flush());
            self::fail("The unique violation must be reported");
        }catch(EntityFlushException $e){
            self::assertCount(1, $e->getRevertedEntities());
            self::assertSame($second, $e->getRevertedEntities()[0]);
            self::assertStringContainsString("a", $e->describeReverted()[0]);
            self::assertTrue($e->isUniqueViolation());
        }
        // memory matches the database again, and nothing is left to send
        self::assertSame("b", $second->name);
        self::assertSame(0, $second->coins);
        self::assertFalse($context->hasPending());
        $counter->reset();
        GeneratorRunner::await($context->flush());
        self::assertSame([], $counter->roundTrips);

        // a later change of the same entity is sent on its own
        $second->coins = 5;
        GeneratorRunner::await($context->flush());
        self::assertSame(5, $this->row(2)["coins"]);
        self::assertSame("b", $this->row(2)["name"]);
    }

    // ---- transactions share the objects of the database ----

    public function testATransactionUsesTheObjectsOfTheDatabase() : void{
        $user = $this->addedUser("Steve");
        $seen = GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
            $found = yield from $tx->entities(User::class)->findById(1);
            $list = yield from $tx->entities(User::class)->findAll();
            return [$found, $list];
        }));
        self::assertIsArray($seen);
        self::assertSame($user, $seen[0]);
        self::assertSame([$user], $seen[1]);
    }

    public function testACommittedChangeIsSeenByTheStaleObject() : void{
        $user = $this->addedUser("Steve");
        GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
            $inTx = yield from $tx->entities(User::class)->findById(1);
            self::assertInstanceOf(User::class, $inTx);
            $inTx->coins += 100;
        }));
        self::assertSame(100, $user->coins);
        $user->coins += 5;
        GeneratorRunner::await($this->db->flush());
        self::assertSame(105, $this->row(1)["coins"]);
    }

    public function testARolledBackTransactionRestoresTheValues() : void{
        $user = $this->addedUser("Steve");
        $user->tags = ["a"];
        GeneratorRunner::await($this->db->flush());
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
                $repo = $tx->entities(User::class);
                $inTx = yield from $repo->findById(1);
                self::assertInstanceOf(User::class, $inTx);
                $inTx->coins = 42;
                $inTx->tags[] = "b";
                $inTx->nick = "N";
                yield from $repo->save($inTx);
                $created = new User();
                $created->name = "Alex";
                yield from $repo->add($created);
                throw new RuntimeException("abort");
            }));
            self::fail("The exception must reach the caller");
        }catch(RuntimeException){
        }
        self::assertSame(0, $user->coins);
        self::assertSame(["a"], $user->tags);
        self::assertNull($user->nick);
        self::assertSame(0, $this->row(1)["coins"]);
        // nothing is left to write: the values are the ones of the database again
        GeneratorRunner::await($this->db->flush());
        self::assertSame(0, $this->row(1)["coins"]);
        self::assertSame(1, GeneratorRunner::await($this->users->count()));
        // the object is still managed and can be changed
        $user->coins = 7;
        GeneratorRunner::await($this->db->flush());
        self::assertSame(7, $this->row(1)["coins"]);
    }

    public function testARolledBackTransactionKeepsChangesThatWereNotSentYet() : void{
        $user = $this->addedUser("Steve");
        $user->nick = "before";
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
                $inTx = yield from $tx->entities(User::class)->findById(1);
                self::assertInstanceOf(User::class, $inTx);
                $inTx->coins = 3;
                throw new RuntimeException("abort");
            }));
        }catch(RuntimeException){
        }
        self::assertSame(0, $user->coins);
        self::assertSame("before", $user->nick);
        GeneratorRunner::await($this->db->flush());
        self::assertSame("before", $this->row(1)["nick"]);
        self::assertSame(0, $this->row(1)["coins"]);
    }

    public function testARolledBackRemoveBringsTheEntityBack() : void{
        $user = $this->addedUser("Steve");
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
                $repo = $tx->entities(User::class);
                $inTx = yield from $repo->findById(1);
                self::assertInstanceOf(User::class, $inTx);
                yield from $repo->remove($inTx);
                throw new RuntimeException("abort");
            }));
        }catch(RuntimeException){
        }
        self::assertTrue($this->users->isPersisted($user));
        self::assertSame($user, GeneratorRunner::await($this->users->findById(1)));
        $user->coins = 4;
        GeneratorRunner::await($this->db->flush());
        self::assertSame(4, $this->row(1)["coins"]);
    }

    public function testAnEntityLoadedByARolledBackTransactionIsDetached() : void{
        $this->addedUser("Steve");
        $this->users->evict($this->addedUser("Alex"));
        $kept = null;
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use (&$kept) : Generator{
                $kept = yield from $tx->entities(User::class)->findById(2);
                throw new RuntimeException("abort");
            }));
        }catch(RuntimeException){
        }
        self::assertInstanceOf(User::class, $kept);
        self::assertFalse($this->users->isPersisted($kept));
        self::assertSame("Alex", $kept->name);
        $reloaded = GeneratorRunner::await($this->users->findById(2));
        self::assertInstanceOf(User::class, $reloaded);
        self::assertNotSame($kept, $reloaded);
    }

    // ---- close ----

    public function testAClosedDatabaseRefusesEntityWork() : void{
        $db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        $repo = $db->entities(User::class);
        GeneratorRunner::await($repo->createTable());
        $user = $this->newUser("Steve");
        GeneratorRunner::await($repo->add($user));
        $db->close();
        self::assertSame("Steve", $user->name);
        foreach([
            "persist" => static fn() => $repo->persist(new User()),
            "add" => static fn() => GeneratorRunner::await($repo->add(new User())),
            "save" => static fn() => GeneratorRunner::await($repo->save($user)),
            "set" => static function() use ($user) : void{
                $user->coins = 5;
            },
            "entities" => static fn() => $db->entities(User::class)
        ] as $name => $action){
            try{
                $action();
                self::fail($name . " must throw");
            }catch(DatabaseClosedException $e){
                self::assertStringContainsString("database is closed", $e->getMessage(), $name);
            }
        }
    }

    public function testCloseNamesTheEntitiesThatCouldNotBeSaved() : void{
        $db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        $repo = $db->entities(User::class);
        GeneratorRunner::await($repo->createTable());
        GeneratorRunner::await($repo->add($this->newUser("Steve")));
        $repo->persist($this->newUser("Steve"));
        try{
            $db->close();
            self::fail("The unsaved entity must be reported");
        }catch(EntityFlushException $e){
            self::assertCount(1, $e->describeDropped());
            self::assertStringContainsString("Steve", $e->describeDropped()[0]);
        }
        // closed anyway
        $this->expectException(DatabaseClosedException::class);
        $db->entities(User::class);
    }

    // ---- values ----

    public function testAReferenceToAScalarCannotBypassTheTracking() : void{
        $user = $this->addedUser("Steve");
        $reference = &$user->coins;
        $reference = 999;
        self::assertSame(0, $user->coins);
        GeneratorRunner::await($this->db->flush());
        self::assertSame(0, $this->row(1)["coins"]);
        $user->coins = 3;
        self::assertSame(3, $user->coins);
    }

    public function testADetachedEntityCannotBeChangedThroughAnArrayReference() : void{
        $user = $this->addedUser("Steve");
        GeneratorRunner::await($this->users->remove($user));
        $tags = &$user->tags;
        $tags[] = "x";
        self::assertSame([], $user->tags);
    }

    public function testOneObjectCannotBePersistedByTwoRepositories() : void{
        $other = (new EntityContext($this->db, null, true))->repository(User::class);
        $user = $this->newUser("Steve");
        $this->users->persist($user);
        try{
            $other->persist($user);
            self::fail("Two repositories must not queue one object");
        }catch(LogicException $e){
            self::assertStringContainsString("already persisted", $e->getMessage());
        }
        GeneratorRunner::await($this->db->flush());
        self::assertSame(1, GeneratorRunner::await($this->users->count()));

        $inTx = $this->newUser("Alex");
        $this->users->persist($inTx);
        $this->expectException(LogicException::class);
        GeneratorRunner::await($this->db->transaction(function(Transaction $tx) use ($inTx) : Generator{
            $tx->entities(User::class)->persist($inTx);
            yield from [];
        }));
    }

    // ---- statements ----

    public function testUpdatesOfTheSameColumnsShareOneStatement() : void{
        $this->addedUser("a");
        $this->addedUser("b");
        $counter = new CountingRunner($this->db);
        $context = new EntityContext($counter, null, true);
        $repo = $context->repository(User::class);
        $loadedA = GeneratorRunner::await($repo->findById(1));
        $loadedB = GeneratorRunner::await($repo->findById(2));
        self::assertInstanceOf(User::class, $loadedA);
        self::assertInstanceOf(User::class, $loadedB);
        $counter->reset();
        $loadedA->coins = 1;
        $loadedA->nick = "x";
        $loadedB->nick = "y";
        $loadedB->coins = 2;
        GeneratorRunner::await($context->flush());
        self::assertCount(2, $counter->roundTrips[0]);
        // the order of the assignments does not matter: both rows get the statement of the same column set
        self::assertSame($counter->roundTrips[0][0], $counter->roundTrips[0][1]);
        self::assertSame(["coins" => 2, "nick" => "y"], $this->row(2, ["coins", "nick"]));
    }

    public function testUpdatesOfSeveralEntitiesCanShareOneStatement() : void{
        foreach(["a", "b", "c", "d"] as $name){
            $this->addedUser($name);
        }
        $counter = new CountingRunner($this->db);
        $context = new EntityContext($counter, null, true, groupUpdates: true);
        $repo = $context->repository(User::class);
        $all = GeneratorRunner::await($repo->findAll());
        self::assertIsArray($all);
        $loaded = [];
        foreach($all as $entity){
            self::assertInstanceOf(User::class, $entity);
            $loaded[] = $entity;
        }
        self::assertCount(4, $loaded);
        $counter->reset();
        $loaded[0]->coins = 10;
        $loaded[0]->nick = "n0";
        $loaded[1]->coins = 20;
        $loaded[1]->nick = null;
        $loaded[2]->coins = 30;
        $loaded[2]->nick = "n2";
        $loaded[3]->coins = 5;
        GeneratorRunner::await($context->flush());

        // three rows changed coins and nick, one changed only coins
        self::assertCount(2, $counter->roundTrips[0]);
        self::assertStringContainsString("CASE", $counter->roundTrips[0][0]);
        self::assertSame(
            [["coins" => 10, "nick" => "n0"], ["coins" => 20, "nick" => null], ["coins" => 30, "nick" => "n2"], ["coins" => 5, "nick" => null]],
            array_map(fn(int $id) : array => $this->row($id, ["coins", "nick"]), [1, 2, 3, 4])
        );
    }

    // ---- hooks and API ----

    public function testOnLoadRunsForLoadedEntitiesOnly() : void{
        $notes = $this->db->entities(Note::class);
        GeneratorRunner::await($notes->createTable());
        $note = new Note();
        $note->text = "hello";
        GeneratorRunner::await($notes->add($note));
        self::assertSame(0, $note->loads);

        $other = (new EntityContext($this->db, null, true))->repository(Note::class);
        $loaded = GeneratorRunner::await($other->findById(1));
        self::assertInstanceOf(Note::class, $loaded);
        self::assertSame(1, $loaded->loads);
        self::assertSame("HELLO", $loaded->upper);
        // the identity map does not load it again
        self::assertSame($loaded, GeneratorRunner::await($other->findById(1)));
        self::assertSame(1, $loaded->loads);

        GeneratorRunner::await($this->db->raw("UPDATE notes SET text = 'bye' WHERE id = 1")->run());
        GeneratorRunner::await($other->refresh($loaded));
        self::assertSame(2, $loaded->loads);
        self::assertSame("BYE", $loaded->upper);
    }

    public function testFindOrNewReturnsTheStoredOrAQueuedNewEntity() : void{
        $steve = $this->addedUser("Steve");
        $found = GeneratorRunner::await($this->users->findOrCreate(["name" => "Steve"]));
        self::assertSame($steve, $found);

        $new = GeneratorRunner::await($this->users->findOrCreate(
            ["name" => "Alex"],
            static function(User $user) : void{
                $user->coins = 50;
            }
        ));
        self::assertInstanceOf(User::class, $new);
        self::assertSame("Alex", $new->name);
        self::assertSame(50, $new->coins);
        self::assertFalse($this->users->isPersisted($new));
        GeneratorRunner::await($this->db->flush());
        self::assertTrue($this->users->isPersisted($new));
        self::assertSame(2, $new->id);
        self::assertSame(50, $this->row(2)["coins"]);

        $this->expectException(InvalidArgumentException::class);
        GeneratorRunner::await($this->users->findOrCreate(["name" => ["a", "b"]]));
    }

    public function testDeleteByRemovesRowsAndDetachesLoadedEntities() : void{
        $keep = $this->addedUser("keep");
        $gone = $this->addedUser("gone");
        $queued = $this->newUser("queued");
        $queued->coins = 7;
        $this->users->persist($queued);

        // the queued entity was never inserted, so only its row-less twin is dropped: one row is deleted
        self::assertSame(1, GeneratorRunner::await($this->users->deleteBy(["name" => ["gone", "queued"]])));
        self::assertFalse($this->users->isPersisted($gone));
        self::assertFalse($this->users->isPersisted($queued));
        self::assertTrue($this->users->isPersisted($keep));
        self::assertSame(1, GeneratorRunner::await($this->users->count()));
        self::assertNull(GeneratorRunner::await($this->users->findById(2)));
        try{
            $gone->__set("coins", 1);
            self::fail("A deleted entity is detached");
        }catch(LogicException){
        }
        $this->expectException(InvalidArgumentException::class);
        GeneratorRunner::await($this->users->deleteBy([]));
    }

    public function testEvictDetachesAndTheNextLoadCreatesANewObject() : void{
        $user = $this->addedUser("Steve");
        $user->coins = 5;
        try{
            $this->users->evict($user);
            self::fail("An entity with unsaved changes cannot be evicted");
        }catch(LogicException $e){
            self::assertStringContainsString("unsaved", $e->getMessage());
        }
        GeneratorRunner::await($this->users->save($user));
        $this->users->evict($user);
        self::assertFalse($this->users->isPersisted($user));
        $again = GeneratorRunner::await($this->users->findById(1));
        self::assertInstanceOf(User::class, $again);
        self::assertNotSame($user, $again);
        self::assertSame(5, $again->coins);
    }

    public function testTheApiEdgeNamesWhatIsWrong() : void{
        try{
            (new ReflectionMethod($this->db, "entities"))->invoke($this->db, stdClass::class);
            self::fail("A class that is no entity must be rejected");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("stdClass must extend", $e->getMessage());
        }
        try{
            GeneratorRunner::await($this->users->findById("abc"));
            self::fail("The id of a user is an int");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("int", $e->getMessage());
            self::assertStringContainsString("string given", $e->getMessage());
        }
        try{
            GeneratorRunner::await($this->users->findBy(["nickname" => "x"]));
            self::fail("An unknown property must be rejected");
        }catch(InvalidArgumentException $e){
            self::assertStringContainsString("nickname", $e->getMessage());
        }
        $accounts = $this->db->entities(Account::class);
        $this->expectException(InvalidArgumentException::class);
        GeneratorRunner::await($accounts->findById(5));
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

    private function busy() : SqlException{
        return SqlException::fromSqlite("database is locked", "", 5);
    }

    private function expectFlushFailure(EntityContext $context) : void{
        try{
            GeneratorRunner::await($context->flush());
            self::fail("The failure must be reported");
        }catch(EntityFlushException){
        }
    }

    /**
     * @param list<string> $columns
     *
     * @return array<mixed>
     */
    private function row(int $id, array $columns = ["coins", "nick", "name"]) : array{
        $row = GeneratorRunner::await($this->db->raw(
            "SELECT " . implode(", ", $columns) . " FROM users WHERE id = ?",
            [$id]
        )->fetchOne());
        return is_array($row) ? $row : [];
    }

    /**
     * @return array{StepExecutor, Database}
     */
    private function stepped() : array{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        $this->files[] = $file;
        $executor = new StepExecutor($file);
        $db = StepExecutor::database($executor);
        GeneratorRunner::start($db->entities(User::class)->createTable());
        $executor->drain([0, 1]);
        return [$executor, $db];
    }
}
