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
use kim\present\libdb\dialect\MysqlDialect;
use kim\present\libdb\dialect\SqliteDialect;
use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;
use kim\present\libdb\entity\EntityContext;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityMetadata;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\dsl\Account;
use kim\present\libdb\tests\dsl\Rank;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\Transaction;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Runs the entity layer end to end on a direct database: SQLite in memory, or MySQL (see {@link TestDatabase}). */
#[Group("mysql")]
final class EntityTest extends TestCase{
    private Database $db;
    /** @var EntityRepository<User> */
    private EntityRepository $users;

    protected function setUp() : void{
        $this->db = TestDatabase::open();
        $this->users = $this->db->entities(User::class);
        GeneratorRunner::await($this->users->createTable());
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testMetadataInfersColumns() : void{
        $table = EntityMetadata::of(User::class)->table;
        self::assertSame("users", $table->getName());
        $sqlite = new SqliteDialect();
        $mysql = new MysqlDialect();
        $columns = [];
        foreach($table->getColumns() as $column){
            $columns[$column->getName()] = $column;
        }
        self::assertSame(["id", "name", "coins", "nick", "active", "rank", "tags"], array_keys($columns));
        self::assertSame("INT", $columns["id"]->getType()->getSqlType($mysql));
        self::assertTrue($columns["id"]->isAutoIncrement());
        self::assertSame("VARCHAR(32)", $columns["name"]->getType()->getSqlType($mysql));
        self::assertTrue($columns["name"]->isUnique());
        self::assertSame(0, $columns["coins"]->getDefault());
        self::assertTrue($columns["nick"]->getType()->isNullable());
        self::assertFalse($columns["nick"]->hasDefault());
        self::assertSame(1, $columns["active"]->getDefault());
        self::assertSame("member", $columns["rank"]->getDefault());
        self::assertSame("JSON", $columns["tags"]->getType()->getSqlType($mysql));
        self::assertSame("TEXT", $columns["tags"]->getType()->getSqlType($sqlite));
        self::assertFalse($columns["tags"]->hasDefault());
        self::assertSame(["idx_users_coins"], array_map(static fn($index) => $index->name, $table->getIndexes()));

        $account = EntityMetadata::of(Account::class)->table;
        self::assertSame("account", $account->getName());
        self::assertSame(
            ["uuid", "balance", "ratio", "bio", "avatar", "display_name", "rank", "stats"],
            array_map(static fn($column) => $column->getName(), $account->getColumns())
        );
        self::assertSame(
            ["idx_account_display_name_rank", "uq_account_display_name_rank"],
            array_map(static fn($index) => $index->name, $account->getIndexes())
        );
        self::assertSame(
            "BIGINT",
            $account->getColumns()[1]->getType()->getSqlType($mysql)
        );
    }

    public function testMetadataRejectsUnsupportedClasses() : void{
        $noId = new class extends Entity{
            public int $x = 0;
        };
        $badType = new class extends Entity{
            #[Id]
            public int $id;
            public object $thing;
        };
        $readonly = new class extends Entity{
            #[Id]
            public int $id;

            public function __construct(public readonly int $locked = 0){}
        };
        $badString = new class extends Entity{
            #[Id, AutoIncrement]
            public string $id;
        };
        $badAttribute = new class extends Entity{
            #[Id]
            public int $id;
            #[Varchar(10)]
            public int $n = 0;
        };
        $expected = [
            $noId::class => "#[Id]",
            $badType::class => "object",
            $readonly::class => "readonly",
            $badString::class => "int",
            $badAttribute::class => "string attribute"
        ];
        foreach($expected as $class => $needle){
            try{
                EntityMetadata::of($class);
                self::fail("Expected a LogicException for " . $needle);
            }catch(LogicException $e){
                self::assertStringContainsString($needle, $e->getMessage());
            }
        }
    }

    public function testAddFillsTheIdAndKeepsDefaults() : void{
        $user = $this->newUser("Steve");
        GeneratorRunner::await($this->users->add($user));
        self::assertSame(1, $user->id);
        self::assertSame("Steve", $user->name);
        self::assertSame(0, $user->coins);
        self::assertNull($user->nick);
        self::assertTrue($user->active);
        self::assertSame(Rank::MEMBER, $user->rank);
        self::assertSame([], $user->tags);
        self::assertFalse(isset($user->nick));
        self::assertSame(
            ["name" => "Steve", "rank" => "member", "tags" => "[]"],
            $this->row(1, ["name", "rank", "tags"])
        );
    }

    public function testPersistAndFlushInsertManyRowsWithIds() : void{
        $counter = new CountingRunner($this->db);
        $repo = (new EntityContext($counter, null, true))->repository(User::class);
        $users = [$this->newUser("a"), $this->newUser("b"), $this->newUser("c")];
        foreach($users as $user){
            $repo->persist($user);
        }
        $other = $this->newUser("d");
        $other->id = 10;
        $repo->persist($other);
        self::assertSame([], $counter->roundTrips);

        GeneratorRunner::await($repo->flush());
        self::assertCount(1, $counter->roundTrips);
        if(TestDatabase::isMysql()){
            // MySQL does not promise consecutive ids in one multi-row INSERT, so each generated id has its own statement
            self::assertCount(4, $counter->roundTrips[0]);
        }else{
            // a, b and c have the same shape and share one multi-row INSERT, d has its own id and its own statement
            self::assertCount(2, $counter->roundTrips[0]);
            self::assertSame(2, substr_count($counter->roundTrips[0][0], "), (")); // three rows
        }
        self::assertSame([1, 2, 3, 10], array_map(static fn(User $user) : int => $user->id, [...$users, $other]));
        self::assertSame("c", $this->row(3, ["name"])["name"] ?? null);
        self::assertSame("d", $this->row(10, ["name"])["name"] ?? null);
        self::assertSame($users[1], GeneratorRunner::await($repo->findById(2)));
    }

    public function testIdentityMapAnswersFindByIdWithoutQuery() : void{
        $counter = new CountingRunner($this->db);
        $repo = (new EntityContext($counter, null, true))->repository(User::class);
        $user = $this->newUser("Steve");
        GeneratorRunner::await($repo->add($user));
        $counter->reset();

        self::assertSame($user, GeneratorRunner::await($repo->findById(1)));
        self::assertSame([], $counter->roundTrips);

        $found = GeneratorRunner::await($repo->findOneBy(["name" => "Steve"]));
        self::assertSame($user, $found);
        self::assertNull(GeneratorRunner::await($repo->findById(99)));
        self::assertCount(2, $counter->roundTrips);
    }

    public function testFlushSendsOnlyChangedColumnsInOneBatch() : void{
        TestDatabase::skipOnMysql("asserts the quoting of the SQLite statements");
        $counter = new CountingRunner($this->db);
        $context = new EntityContext($counter, null, true);
        $repo = $context->repository(User::class);
        $a = $this->newUser("a");
        $b = $this->newUser("b");
        $repo->persist($a);
        $repo->persist($b);
        GeneratorRunner::await($context->flush());
        $counter->reset();

        $a->coins += 10;
        $b->nick = "B";
        $b->rank = Rank::ADMIN;
        $a->name = "a";
        $c = $this->newUser("c");
        $repo->persist($c);
        GeneratorRunner::await($context->flush());

        self::assertCount(1, $counter->roundTrips);
        [$insert, $updateA, $updateB] = $counter->roundTrips[0];
        self::assertStringStartsWith("INSERT", $insert);
        self::assertSame("UPDATE \"users\" SET \"coins\" = ? WHERE (\"users\".\"id\" = ?)", $updateA);
        self::assertStringContainsString("SET \"nick\" = ?, \"rank\" = ?", $updateB);
        self::assertSame(["coins" => 10], $this->row(1, ["coins"]));
        self::assertSame(["nick" => "B", "rank" => "admin"], $this->row(2, ["nick", "rank"]));

        $counter->reset();
        $a->coins = 10;
        GeneratorRunner::await($context->flush());
        self::assertSame([], $counter->roundTrips);
    }

    public function testArrayChangesAreTracked() : void{
        $user = $this->addedUser("Steve");
        $user->tags[] = "x";
        $user->tags[] = "y";
        GeneratorRunner::await($this->users->save($user));
        self::assertSame(["x", "y"], $this->tags(1));

        $user->tags = ["z"];
        GeneratorRunner::await($this->db->flush());
        self::assertSame(["z"], $this->tags(1));


        // a loaded entity tracks array changes as well
        $other = (new EntityContext($this->db, null, true))->repository(User::class);
        $loaded = GeneratorRunner::await($other->findById(1));
        self::assertInstanceOf(User::class, $loaded);
        self::assertNotSame($user, $loaded);
        $loaded->tags[] = "q";
        GeneratorRunner::await($other->flush());
        self::assertSame(["z", "q"], $this->tags(1));
    }

    public function testAssignmentsAreCheckedAndCompoundOperatorsWork() : void{
        $user = $this->addedUser("Steve");
        $user->coins += 5;
        $user->coins++;
        $user->nick ??= "S";
        self::assertSame(6, $user->coins);
        self::assertSame("S", $user->nick);

        $set = static function(User $user, string $name, mixed $value) : void{
            $user->__set($name, $value);
        };
        try{
            $set($user, "coins", "many");
            self::fail("A string must not fit an int property");
        }catch(InvalidArgumentException){
            self::assertSame(6, $user->coins);
        }
        try{
            $set($user, "nick", 5);
            self::fail("An int must not fit a string property");
        }catch(InvalidArgumentException){
            self::assertSame("S", $user->nick);
        }
        try{
            $set($user, "id", 5);
            self::fail("The id must not be changed");
        }catch(LogicException){
            self::assertSame(1, $user->id);
        }
        $this->expectException(LogicException::class);
        $set($user, "missing", 1);
    }

    public function testManagedEntitiesCannotBeCloned() : void{
        $user = $this->addedUser("Steve");
        $plain = $this->newUser("Alex");
        self::assertSame("Alex", (clone $plain)->name);
        $this->expectException(LogicException::class);
        $copy = clone $user;
        self::assertNotSame($user, $copy);
    }

    public function testStringIdsReadonlyIdsAndColumnTypesRoundTrip() : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        try{
            $db = TestDatabase::openFile($file, true);
            $accounts = $db->entities(Account::class);
            GeneratorRunner::await($accounts->createTable());
            $account = new Account("abc");
            $account->balance = 5_000_000_000;
            $account->ratio = 2.25;
            $account->displayName = "Steve";
            $account->rank = Rank::ADMIN;
            $account->stats = ["kills" => 3];
            GeneratorRunner::await($accounts->add($account));
            $db->close();

            $db = TestDatabase::openFile($file, false);
            $accounts = $db->entities(Account::class);
            $loaded = GeneratorRunner::await($accounts->findById("abc"));
            self::assertInstanceOf(Account::class, $loaded);
            self::assertSame("abc", $loaded->uuid);
            self::assertSame(5_000_000_000, $loaded->balance);
            self::assertSame(2.25, $loaded->ratio);
            self::assertSame("", $loaded->bio);
            self::assertSame("Steve", $loaded->displayName);
            self::assertSame(Rank::ADMIN, $loaded->rank);
            self::assertSame(["kills" => 3], $loaded->stats);

            $loaded->ratio = 3;
            self::assertSame(3.0, $loaded->ratio);
            $loaded->rank = null;
            GeneratorRunner::await($accounts->flush());
            $quote = $db->getDialect()->quoteIdentifier(...);
            $row = GeneratorRunner::await($db->raw("SELECT ratio, " . $quote("rank") . " FROM account")->fetchOne());
            self::assertSame(["ratio" => 3.0, "rank" => null], $row);
            $db->close();
        }finally{
            unlink($file);
        }
    }

    public function testFindByOrderLimitAndCount() : void{
        foreach([["a", 5], ["b", 50], ["c", 500], ["d", 50]] as [$name, $coins]){
            $user = $this->newUser($name);
            $user->coins = $coins;
            $this->users->persist($user);
        }
        $names = static fn(array $users) : array => array_map(static fn(User $user) : string => $user->name, $users);

        // the finders send the queued INSERTs first
        $top = GeneratorRunner::await($this->users->findBy([], ["coins" => "DESC", "name" => "ASC"], 3));
        self::assertIsArray($top);
        self::assertSame(["c", "b", "d"], $names($top));
        $fifty = GeneratorRunner::await($this->users->findBy(["coins" => 50], ["name" => "DESC"]));
        self::assertIsArray($fifty);
        self::assertSame(["d", "b"], $names($fifty));
        self::assertSame(2, GeneratorRunner::await($this->users->count(["coins" => 50])));
        self::assertSame(1, GeneratorRunner::await($this->users->count(["name" => ["a", "zzz"]])));
        self::assertSame(4, GeneratorRunner::await($this->users->count()));
        $match = ["nick" => null, "active" => true, "rank" => [Rank::MEMBER]];
        self::assertSame(4, GeneratorRunner::await($this->users->count($match)));
        $all = GeneratorRunner::await($this->users->findAll());
        self::assertIsArray($all);
        self::assertCount(4, $all);
        $one = GeneratorRunner::await($this->users->findOneBy(["coins" => 500]));
        self::assertInstanceOf(User::class, $one);
        self::assertSame("c", $one->name);

        $col = $this->users->column("coins");
        $query = $this->users->where($col->gt(40))
            ->orderBy($col->desc(), $this->users->column("name"))
            ->limit(2);
        $wrapped = GeneratorRunner::await($query->fetchAll());
        self::assertIsArray($wrapped);
        self::assertSame(3, GeneratorRunner::await($this->users->where($col->gt(40))->limit(1)->count()));
        $skipped = GeneratorRunner::await($this->users->where($col->gt(40))->orderBy($col->desc(), $this->users->column("name"))->offset(1)->fetchOne());
        self::assertInstanceOf(User::class, $skipped);
        self::assertSame("b", $skipped->name);
        self::assertSame(["c", "b"], $names($wrapped));
        self::assertSame($one, $wrapped[0]);

        $this->expectException(InvalidArgumentException::class);
        GeneratorRunner::await($this->users->findBy(["tags" => []]));
    }

    public function testRemoveDetachesTheEntity() : void{
        $user = $this->addedUser("Steve");
        GeneratorRunner::await($this->users->remove($user));
        self::assertNull($this->scalar("SELECT name FROM users WHERE id = 1"));
        self::assertNull(GeneratorRunner::await($this->users->findById(1)));
        self::assertSame("Steve", $user->name);
        $this->expectException(LogicException::class);
        $user->coins = 1;
    }

    public function testRemovingAQueuedEntityOnlyDropsIt() : void{
        $user = $this->newUser("Steve");
        $this->users->persist($user);
        GeneratorRunner::await($this->users->remove($user));
        GeneratorRunner::await($this->users->flush());
        self::assertSame(0, GeneratorRunner::await($this->users->count()));
    }

    public function testRefreshDropsUnsavedChanges() : void{
        $user = $this->addedUser("Steve");
        $user->coins = 7;
        GeneratorRunner::await($this->db->raw("UPDATE users SET nick = 'x' WHERE id = 1")->run());
        GeneratorRunner::await($this->users->refresh($user));
        self::assertSame(0, $user->coins);
        self::assertSame("x", $user->nick);
        GeneratorRunner::await($this->db->flush());
        self::assertSame(0, $this->row(1, ["coins"])["coins"] ?? null);
    }

    public function testPersistRulesAreChecked() : void{
        $user = $this->newUser("Steve");
        $this->users->persist($user);
        try{
            $this->users->persist($user);
            self::fail("Persisting twice must fail");
        }catch(LogicException){
        }
        try{
            $this->users->persist(new User());
            self::fail("A property without a default must be set");
        }catch(LogicException $e){
            self::assertStringContainsString("name", $e->getMessage());
        }
        GeneratorRunner::await($this->db->flush());
        $this->expectException(LogicException::class);
        $this->users->persist($user);
    }

    public function testAFailedInsertDoesNotBlockTheOtherWrites() : void{
        $steve = $this->addedUser("Steve");
        $steve->coins = 9;
        $duplicate = $this->newUser("Steve");
        $fine = $this->newUser("Alex");
        $this->users->persist($duplicate);
        $this->users->persist($fine);
        try{
            GeneratorRunner::await($this->db->flush());
            self::fail("The unique violation must be reported");
        }catch(EntityFlushException $e){
            // the dropped entity is named, and the database error is the cause
            self::assertCount(1, $e->describeDropped());
            self::assertStringContainsString("Steve", $e->describeDropped()[0]);
            self::assertSame([], $e->describeQueued());
            self::assertInstanceOf(SqlException::class, $e->getPrevious());
        }
        self::assertSame(9, $this->row(1, ["coins"])["coins"] ?? null);
        self::assertSame("Alex", $fine->name);
        // MySQL spends an auto-increment value on the rejected row, SQLite does not
        self::assertGreaterThan(1, $fine->id);
        self::assertSame("Alex", $this->row($fine->id, ["name"])["name"] ?? null);
        // the duplicate stays a plain object and is not retried
        GeneratorRunner::await($this->db->flush());
        self::assertSame(2, GeneratorRunner::await($this->users->count()));
    }

    public function testTransactionEntitiesAreFlushedOnCommit() : void{
        $this->addedUser("Steve");
        $shared = GeneratorRunner::await($this->users->findById(1));
        $leaked = GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
            $repo = $tx->entities(User::class);
            $user = yield from $repo->findById(1);
            self::assertInstanceOf(User::class, $user);
            $user->coins = 42;
            $new = new User();
            $new->name = "Alex";
            $repo->persist($new);
            return $user;
        }));
        self::assertInstanceOf(User::class, $leaked);
        self::assertSame(42, $this->row(1, ["coins"])["coins"] ?? null);
        self::assertSame("Alex", $this->scalar("SELECT name FROM users WHERE id = 2"));
        // the transaction used the object of the database, and the object stays usable after it
        self::assertSame($shared, $leaked);
        self::assertSame(42, $leaked->coins);
        $leaked->coins = 1;
        GeneratorRunner::await($this->db->flush());
        self::assertSame(1, $this->row(1, ["coins"])["coins"] ?? null);
    }

    public function testTransactionEntitiesAreRolledBack() : void{
        $this->addedUser("Steve");
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : Generator{
                $repo = $tx->entities(User::class);
                $user = yield from $repo->findById(1);
                self::assertInstanceOf(User::class, $user);
                $user->coins = 42;
                yield from $repo->save($user);
                throw new RuntimeException("abort");
            }));
            self::fail("The exception must reach the caller");
        }catch(RuntimeException){
            self::assertSame(0, $this->row(1, ["coins"])["coins"] ?? null);
        }
    }

    public function testCloseFlushesPendingWork() : void{
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        try{
            $db = TestDatabase::openFile($file, true);
            $repo = $db->entities(User::class);
            GeneratorRunner::await($repo->createTable());
            $user = $this->newUser("Steve");
            GeneratorRunner::await($repo->add($user));
            $user->coins = 3;
            $queued = $this->newUser("Alex");
            $repo->persist($queued);
            $db->close();

            $db = TestDatabase::openFile($file, false);
            $rows = GeneratorRunner::await($db->raw("SELECT name, coins FROM users ORDER BY id")->fetchAll());
            self::assertSame([["name" => "Steve", "coins" => 3], ["name" => "Alex", "coins" => 0]], $rows);
            $db->close();
        }finally{
            unlink($file);
        }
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

    /**
     * @param list<string> $columns
     *
     * @return array<mixed>
     */
    private function row(int $id, array $columns) : array{
        $quote = $this->db->getDialect()->quoteIdentifier(...);
        $sql = "SELECT " . implode(", ", array_map($quote, $columns)) . " FROM users WHERE id = ?";
        $row = GeneratorRunner::await($this->db->raw($sql, [$id])->fetchOne());
        return is_array($row) ? $row : [];
    }

    /** @return array<mixed>|null the decoded tags column of a user row, whatever spacing the database gives the JSON */
    private function tags(int $id) : ?array{
        $json = $this->row($id, ["tags"])["tags"] ?? null;
        $decoded = is_string($json) ? json_decode($json, true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    private function scalar(string $sql) : mixed{
        $row = GeneratorRunner::await($this->db->raw($sql)->fetchOne());
        return is_array($row) ? array_values($row)[0] ?? null : null;
    }
}
