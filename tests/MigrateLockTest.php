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
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\DialectType;
use kim\present\libdb\driver\Driver;
use kim\present\libdb\driver\SqliteDriver;
use kim\present\libdb\MigrationLockException;
use kim\present\libdb\QueryResult;
use kim\present\libdb\tests\docs\snippets\SafeMigration;
use kim\present\libdb\thread\DirectExecutor;
use kim\present\libdb\Transaction;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The lock of `Database::migrate()` (docs/schema.md "Migrations on several servers"): the SQL it sends to MySQL
 * (a scripted driver), what serialises two processes on SQLite (a driver that plays the other process) and, in the
 * `mysql` group, two real {@link Database} instances on one schema.
 */
final class MigrateLockTest extends TestCase{
    /** @var list<Database> */
    private array $open = [];
    /** how many times a step of {@link steps()} ran */
    private int $calls = 0;

    protected function tearDown() : void{
        foreach($this->open as $db){
            $db->close();
        }
        $this->open = [];
        $this->calls = 0;
    }

    private function databaseOn(Driver $driver, DialectType $type) : Database{
        $reflection = new ReflectionClass(Database::class);
        $db = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($db, new DirectExecutor($driver), $type);
        $this->open[] = $db;
        return $db;
    }

    /**
     * @param array<string, int> $replies value of the lock functions by the name of the function
     */
    private function mysqlScript(array $replies = []) : ScriptedDriver{
        $replies += ["GET_LOCK" => 1, "IS_USED_LOCK" => 1];
        return new ScriptedDriver(static function(CompiledQuery $query) use ($replies) : array{
            return match(true){
                str_starts_with($query->sql, "SELECT DATABASE()") => [["d" => "plugins"]],
                str_starts_with($query->sql, "SELECT GET_LOCK") => [["l" => $replies["GET_LOCK"]]],
                str_starts_with($query->sql, "SELECT IS_USED_LOCK") => [["h" => $replies["IS_USED_LOCK"]]],
                default => []
            };
        });
    }

    /** @return array<int, \Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>> */
    private function steps() : array{
        return [1 => function(Transaction $tx) : Generator{
            ++$this->calls;
            yield from $tx->raw("CREATE TABLE t (id INT)")->run();
        }];
    }

    private static function asInt(mixed $value) : int{
        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : -1;
    }

    // ---- the SQL for MySQL ----

    public function testMysqlTakesTheLockAroundTheStepsOnOneConnectionAndReleasesIt() : void{
        $driver = $this->mysqlScript();
        $db = $this->databaseOn($driver, DialectType::MYSQL);
        self::assertSame(1, GeneratorRunner::await($db->migrate("homes", $this->steps())));
        self::assertSame(1, $this->calls);

        self::assertSame([
            "CREATE TABLE IF NOT EXISTS `libdb_migrations` (`name` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL, `version` INT NOT NULL, `applied_at` BIGINT NOT NULL, PRIMARY KEY (`name`, `version`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "SELECT DATABASE() AS d",
            "SELECT GET_LOCK(?, ?) AS l",
            "SELECT version FROM `libdb_migrations` WHERE name = ?",
            "SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS h",
            "BEGIN",
            "SELECT 1 FROM `libdb_migrations` WHERE name = ? AND version = ?",
            "CREATE TABLE t (id INT)",
            "INSERT INTO `libdb_migrations` (name, version, applied_at) VALUES (?, ?, ?)",
            "COMMIT",
            "SELECT RELEASE_LOCK(?)"
        ], $driver->sql());
        //the default wait is 30 seconds, and the name has the schema and the name of the migration
        $lockCalls = array_values(array_filter($driver->sent, static fn(CompiledQuery $q) : bool => str_contains($q->sql, "GET_LOCK")));
        self::assertSame(["libdb_migrate_plugins_homes", 30], $lockCalls[0]->params);
        $release = array_values(array_filter($driver->sent, static fn(CompiledQuery $q) : bool => str_contains($q->sql, "RELEASE_LOCK")));
        self::assertSame(["libdb_migrate_plugins_homes"], $release[0]->params);
    }

    public function testTheTimeoutIsPassedAndALockThatIsNotFreeIsAClearErrorBeforeAnyStep() : void{
        $driver = $this->mysqlScript(["GET_LOCK" => 0]);
        $db = $this->databaseOn($driver, DialectType::MYSQL);
        try{
            GeneratorRunner::await($db->migrate("homes", $this->steps(), 7));
            self::fail("expected a MigrationLockException");
        }catch(MigrationLockException $e){
            self::assertSame("libdb_migrate_plugins_homes", $e->getLockName());
            self::assertStringContainsString("within 7 seconds", $e->getMessage());
            self::assertStringContainsString("another server", $e->getMessage());
        }
        self::assertSame(0, $this->calls);
        foreach($driver->sent as $query){
            self::assertNotSame("BEGIN", $query->sql);
            self::assertStringNotContainsString("RELEASE_LOCK", $query->sql, "a lock that was never taken is not released");
        }
        $lockCalls = array_values(array_filter($driver->sent, static fn(CompiledQuery $q) : bool => str_contains($q->sql, "GET_LOCK")));
        self::assertSame(["libdb_migrate_plugins_homes", 7], $lockCalls[0]->params);
    }

    public function testALockThatTheConnectionLostStopsTheMigrationBeforeTheNextStep() : void{
        $driver = $this->mysqlScript(["IS_USED_LOCK" => 0]);
        $db = $this->databaseOn($driver, DialectType::MYSQL);
        $this->expectException(MigrationLockException::class);
        $this->expectExceptionMessage("was lost");
        try{
            GeneratorRunner::await($db->migrate("homes", $this->steps()));
        }finally{
            self::assertSame(0, $this->calls);
            self::assertContains("SELECT RELEASE_LOCK(?)", $driver->sql());
        }
    }

    public function testALongSchemaAndNameGiveAShortStableLockName() : void{
        $name = str_repeat("n", 60);
        $names = [];
        foreach([$this->mysqlScript(), $this->mysqlScript()] as $driver){
            GeneratorRunner::await($this->databaseOn($driver, DialectType::MYSQL)->migrate($name, $this->steps()));
            $lockCalls = array_values(array_filter($driver->sent, static fn(CompiledQuery $q) : bool => str_contains($q->sql, "GET_LOCK")));
            $lock = $lockCalls[0]->params[0];
            self::assertIsString($lock);
            $names[] = $lock;
        }
        self::assertSame($names[0], $names[1]);
        self::assertLessThanOrEqual(64, strlen($names[0]));
        self::assertMatchesRegularExpression('/^libdb_migrate_[0-9a-f]{40}$/', $names[0]);
    }

    public function testWithoutALockNothingIsLockedAndNoOtherSqlChanges() : void{
        $driver = $this->mysqlScript();
        $db = $this->databaseOn($driver, DialectType::MYSQL);
        self::assertSame(1, GeneratorRunner::await($db->migrate("homes", $this->steps(), null)));
        foreach($driver->sql() as $sql){
            self::assertStringNotContainsString("LOCK", $sql);
        }
        self::assertContains("BEGIN", $driver->sql());
    }

    public function testANegativeTimeoutIsRefused() : void{
        $db = $this->databaseOn($this->mysqlScript(), DialectType::MYSQL);
        $this->expectException(InvalidArgumentException::class);
        GeneratorRunner::await($db->migrate("homes", $this->steps(), -1));
    }

    public function testASingleConnectionPoolDoesNotDeadlockOnTheLock() : void{
        //worker-limit 1 has one connection: the lock and the steps must share it (a second transaction would wait forever)
        $driver = $this->mysqlScript();
        $db = $this->databaseOn($driver, DialectType::MYSQL);
        $steps = $this->steps() + [2 => function(Transaction $tx) : Generator{
            ++$this->calls;
            yield from $tx->raw("ALTER TABLE t ADD COLUMN x INT")->run();
        }];
        self::assertSame(2, GeneratorRunner::await($db->migrate("homes", $steps)));
        self::assertSame(2, $this->calls);
        self::assertCount(2, array_filter($driver->sql(), static fn(string $sql) : bool => $sql === "BEGIN"));
        self::assertCount(1, array_filter($driver->sql(), static fn(string $sql) : bool => str_contains($sql, "GET_LOCK")));
    }

    // ---- SQLite ----

    public function testSqliteHasNoLockAndTheTransactionsOfTheStepsAreImmediate() : void{
        $sent = [];
        $driver = new class(new SqliteDriver(":memory:"), $sent) implements Driver{
            /** @param list<string> $sent */
            public function __construct(private readonly SqliteDriver $inner, public array &$sent){}

            public function execute(CompiledQuery $query) : QueryResult{
                $this->sent[] = $query->sql;
                return $this->inner->execute($query);
            }

            public function executeBatch(array $queries, bool $wrap) : array{
                return $this->inner->executeBatch($queries, $wrap);
            }

            public function close() : void{
                $this->inner->close();
            }
        };
        $db = $this->databaseOn($driver, DialectType::SQLITE);
        self::assertSame(1, GeneratorRunner::await($db->migrate("homes", $this->steps())));
        self::assertSame(1, $this->calls);
        self::assertContains("BEGIN IMMEDIATE", $sent);
        foreach($sent as $sql){
            self::assertStringNotContainsString("GET_LOCK", $sql);
        }
    }

    public function testAStepThatAnotherProcessAppliedWhileThisOneWaitedForTheWriteLockIsSkipped() : void{
        //the other process wins the race: its row is committed after this one read "nothing applied" and before its
        //BEGIN IMMEDIATE returned. The step must not run a second time
        $file = tempnam(sys_get_temp_dir(), "libdb");
        self::assertNotFalse($file);
        try{
            $other = new SqliteDriver($file);
            $driver = new class(new SqliteDriver($file), $other) implements Driver{
                private bool $played = false;

                public function __construct(private readonly SqliteDriver $inner, private readonly SqliteDriver $other){}

                public function execute(CompiledQuery $query) : QueryResult{
                    if($query->sql === "BEGIN IMMEDIATE" && !$this->played){
                        $this->played = true;
                        $this->other->execute(new CompiledQuery(
                            "INSERT INTO libdb_migrations (name, version, applied_at) VALUES ('homes', 1, 0)",
                            [],
                            \kim\present\libdb\QueryMode::CHANGE
                        ));
                    }
                    return $this->inner->execute($query);
                }

                public function executeBatch(array $queries, bool $wrap) : array{
                    return $this->inner->executeBatch($queries, $wrap);
                }

                public function close() : void{
                    $this->inner->close();
                }
            };
            $db = $this->databaseOn($driver, DialectType::SQLITE);
                self::assertSame(1, GeneratorRunner::await($db->migrate("homes", $this->steps())));
            self::assertSame(0, $this->calls, "the step was applied by the other process and must not run again");
            $other->close();
        }finally{
            @unlink($file);
            @unlink($file . "-wal");
            @unlink($file . "-shm");
        }
    }

    // ---- two real servers ----

    #[Group("mysql")]
    public function testASecondServerWaitsForTheLockThenFindsEverythingApplied() : void{
        if(!TestDatabase::isMysql()){
            self::markTestSkipped("the lock needs MySQL");
        }
        $a = TestDatabase::open();
        $b = TestDatabase::openFile("", false);
        $this->open[] = $a;
        $this->open[] = $b;
        $schema = GeneratorRunner::await($a->raw("SELECT DATABASE()")->fetchValue());
        self::assertIsString($schema);
        $lock = "libdb_migrate_" . $schema . "_plugin";

        //server A is in the middle of its migration: it holds the lock
        self::assertSame(1, self::asInt(GeneratorRunner::await($a->raw("SELECT GET_LOCK(?, 5)", [$lock])->fetchValue())));

        $steps = [1 => function(Transaction $tx) : Generator{
            ++$this->calls;
            yield from $tx->raw("CREATE TABLE IF NOT EXISTS migrated (id INT)")->run();
        }];
        $start = microtime(true);
        try{
            GeneratorRunner::await($b->migrate("plugin", $steps, 1));
            self::fail("expected a MigrationLockException");
        }catch(MigrationLockException $e){
            self::assertSame($lock, $e->getLockName());
        }
        self::assertGreaterThanOrEqual(0.9, microtime(true) - $start, "B waited for the lock");
        self::assertSame(0, $this->calls);

        //A finishes: B gets the lock, applies the step, and releases the lock
        self::assertSame(1, self::asInt(GeneratorRunner::await($a->raw("SELECT RELEASE_LOCK(?)", [$lock])->fetchValue())));
        self::assertSame(1, GeneratorRunner::await($b->migrate("plugin", $steps, 5)));
        self::assertSame(1, $this->calls);
        self::assertSame(1, self::asInt(GeneratorRunner::await($a->raw("SELECT GET_LOCK(?, 0)", [$lock])->fetchValue())), "B released the lock");

        //a server that starts afterwards does nothing
        GeneratorRunner::await($a->raw("SELECT RELEASE_LOCK(?)", [$lock])->run());
        self::assertSame(1, GeneratorRunner::await($a->migrate("plugin", $steps)));
        self::assertSame(1, $this->calls);
    }

    #[Group("mysql")]
    public function testTheStepThatDocsShowForRunningTwiceWorksOnMysqlAndAHalfAppliedStepRunsAgain() : void{
        if(!TestDatabase::isMysql()){
            self::markTestSkipped("information_schema is MySQL");
        }
        $db = TestDatabase::open();
        $this->open[] = $db;
        GeneratorRunner::await($db->raw("CREATE TABLE homes (owner VARCHAR(36) NOT NULL, name VARCHAR(32) NOT NULL)")->run());
        $step = SafeMigration::addWorldColumn(...);
        self::assertSame(1, GeneratorRunner::await($db->migrate("homes", [1 => $step])));
        //MySQL committed the ALTER, then the server crashed before the version was recorded: the row is gone, the column is not
        GeneratorRunner::await($db->raw("DELETE FROM libdb_migrations")->run());
        self::assertSame(1, GeneratorRunner::await($db->migrate("homes", [1 => $step])));
        $columns = GeneratorRunner::await($db->raw(
            "SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homes'"
        )->fetchValue());
        self::assertSame(3, self::asInt($columns));
        //a step with a plain ALTER fails the second time: this is what the recipe protects against
        GeneratorRunner::await($db->raw("DELETE FROM libdb_migrations")->run());
        $naive = static function(Transaction $tx) : Generator{
            yield from $tx->raw("ALTER TABLE homes ADD COLUMN world VARCHAR(64) NOT NULL DEFAULT 'world'")->run();
        };
        $this->expectException(\kim\present\libdb\SqlException::class);
        GeneratorRunner::await($db->migrate("homes", [1 => $naive]));
    }

    #[Group("mysql")]
    public function testAnotherMigrationNameIsNotBlockedByTheLock() : void{
        if(!TestDatabase::isMysql()){
            self::markTestSkipped("the lock needs MySQL");
        }
        $a = TestDatabase::open();
        $b = TestDatabase::openFile("", false);
        $this->open[] = $a;
        $this->open[] = $b;
        $schema = GeneratorRunner::await($a->raw("SELECT DATABASE()")->fetchValue());
        self::assertIsString($schema);
        GeneratorRunner::await($a->raw("SELECT GET_LOCK(?, 5)", ["libdb_migrate_" . $schema . "_plugin"])->run());
        self::assertSame(1, GeneratorRunner::await($b->migrate("other-plugin", $this->steps(), 1)));
    }

    public function testTheNameColumnIsCaseSensitiveSoNamesThatDifferByCaseAreSeparateMigrations() : void{
        $db = TestDatabase::open();
        $this->open[] = $db;
        $step = [1 => function(Transaction $tx) : Generator{
            ++$this->calls;
            yield from $tx->raw("SELECT 1")->run();
        }];
        self::assertSame(1, GeneratorRunner::await($db->migrate("Homes", $step)));
        //the server default of MySQL 8 (utf8mb4_0900_ai_ci) would find "Homes" for "homes" and skip this step
        self::assertSame(1, GeneratorRunner::await($db->migrate("homes", $step)));
        self::assertSame(2, $this->calls);
        $rows = GeneratorRunner::await($db->raw("SELECT name FROM libdb_migrations ORDER BY name")->fetchAll());
        self::assertIsArray($rows);
        self::assertSame(["Homes", "homes"], array_column($rows, "name"));
        if(TestDatabase::isMysql()){
            $collation = GeneratorRunner::await($db->raw(
                "SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME = 'libdb_migrations' AND COLUMN_NAME = 'name'"
            )->fetchValue());
            self::assertSame("utf8mb4_bin", $collation);
        }
    }
}
