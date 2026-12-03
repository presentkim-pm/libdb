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

namespace kim\present\libdb\tests\docs;

use DomainException;
use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\DialectType;
use kim\present\libdb\driver\SqliteDriver;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\SqlException;
use kim\present\libdb\tests\docs\snippets\CoinTransactions;
use kim\present\libdb\tests\docs\snippets\GiveCoins;
use kim\present\libdb\tests\docs\snippets\LoadOrCreate;
use kim\present\libdb\tests\docs\snippets\OutcomeUnknown;
use kim\present\libdb\tests\docs\snippets\PlayerRow;
use kim\present\libdb\tests\docs\snippets\RetryTransaction;
use kim\present\libdb\tests\docs\snippets\SafeMigration;
use kim\present\libdb\tests\docs\snippets\SafeSearch;
use kim\present\libdb\tests\docs\snippets\Shutdown;
use kim\present\libdb\tests\dsl\Users;
use kim\present\libdb\tests\GeneratorRunner;
use kim\present\libdb\thread\DirectExecutor;
use kim\present\libdb\Transaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SimpleLogger;

/**
 * Runs the recipes of docs/transactions.md, docs/errors.md and docs/multi-server.md: the snippets are real files in
 * tests/docs/snippets (analysed by PHPStan like the rest of the tests), these tests run them, and the pages must show
 * the marked region of each file as it is. On SQLite, with a driver that loses a COMMIT where the page talks about one.
 */
final class DocsSnippetsTest extends TestCase{
    private Database $db;
    private FaultyDriver $driver;

    protected function setUp() : void{
        $this->driver = new FaultyDriver(new SqliteDriver(":memory:"));
        $reflection = new ReflectionClass(Database::class);
        $this->db = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()?->invoke($this->db, new DirectExecutor($this->driver), DialectType::SQLITE);
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    // ---- docs/transactions.md ----

    public function testTheMoveExampleCommitsBothUpdatesAndReturnsTheResultOfTheBody() : void{
        $users = $this->users();
        self::assertSame(50, GeneratorRunner::await(CoinTransactions::move($this->db, $users)));
        self::assertSame([100, 250], $this->coins());
    }

    public function testTheSpendExampleRollsBackAndTheExceptionReachesTheCaller() : void{
        $users = $this->users();
        for($left = 100; $left >= 0; $left -= 50){
            GeneratorRunner::await(CoinTransactions::spend($this->db, $users));
            self::assertSame($left, $this->coinsOf("Steve"));
        }
        try{
            GeneratorRunner::await(CoinTransactions::spend($this->db, $users));
            self::fail("expected the DomainException of the body");
        }catch(DomainException $e){
            self::assertSame("Not enough coins", $e->getMessage());
        }
        self::assertSame(0, $this->coinsOf("Steve"));
    }

    public function testTheRetryLoopRunsATransientFailureAgainAndNothingElse() : void{
        $attempts = 0;
        $body = function(Transaction $tx) use (&$attempts) : Generator{
            yield from $tx->raw("CREATE TABLE IF NOT EXISTS tries (n INTEGER)")->run();
            yield from $tx->raw("INSERT INTO tries (n) VALUES (?)", [++$attempts])->run();
            if($attempts < 3){
                throw SqlException::fromMysql("Deadlock found when trying to get lock", "", 1213);
            }
            return "done";
        };
        self::assertSame("done", GeneratorRunner::await(RetryTransaction::run($this->db, $body)));
        self::assertSame(3, $attempts);
        //the two failed attempts were rolled back: only the last insert is there
        self::assertSame(1, GeneratorRunner::await($this->db->raw("SELECT COUNT(*) FROM tries")->fetchValue()));
    }

    public function testTheRetryLoopGivesUpAfterTheAttemptsAndKeepsThePermanentErrorsAndUnknownOutcomes() : void{
        foreach([
            "attempts used up" => [SqlException::fromMysql("Lock wait timeout exceeded", "", 1205), 3],
            "permanent" => [SqlException::fromMysql("Duplicate entry", "", 1062), 1],
            "outcome unknown" => [SqlException::fromMysql("Lost connection", "COMMIT", 2013, null, true), 1]
        ] as $name => [$error, $expectedAttempts]){
            $attempts = 0;
            try{
                GeneratorRunner::await(RetryTransaction::run(
                    $this->db,
                    static function(Transaction $tx) use ($error, &$attempts) : Generator{
                        ++$attempts;
                        yield from [];
                        throw $error;
                    }
                ));
                self::fail($name . ": expected the SqlException");
            }catch(SqlException $e){
                self::assertSame($error, $e, $name);
            }
            self::assertSame($expectedAttempts, $attempts, $name);
        }
    }

    // ---- docs/errors.md ----

    public function testAFreshTransferHappensOnce() : void{
        $this->transferTables();
        self::assertTrue(GeneratorRunner::await(OutcomeUnknown::transfer($this->db, "op-1", "a", "b", 50)));
        self::assertSame([50, 150], $this->walletCoins());
        self::assertSame(1, $this->transferRows("op-1"));
    }

    public function testALostCommitThatWasAppliedIsRecognisedByTheRowOfTheOperation() : void{
        $this->transferTables();
        $this->driver->loseNextCommit(true);
        self::assertTrue(GeneratorRunner::await(OutcomeUnknown::transfer($this->db, "op-1", "a", "b", 50)));
        self::assertSame([50, 150], $this->walletCoins());
    }

    public function testALostCommitThatWasNotAppliedIsRunAgainWithTheSameKeyAndHappensOnce() : void{
        $this->transferTables();
        $this->driver->loseNextCommit(false);
        self::assertFalse(GeneratorRunner::await(OutcomeUnknown::transfer($this->db, "op-1", "a", "b", 50)));
        self::assertSame([100, 100], $this->walletCoins());
        self::assertSame(0, $this->transferRows("op-1"));

        self::assertTrue(GeneratorRunner::await(OutcomeUnknown::transfer($this->db, "op-1", "a", "b", 50)));
        self::assertSame([50, 150], $this->walletCoins());
    }

    public function testRepeatingACommittedOperationFailsWithAUniqueViolationAndMovesNothing() : void{
        $this->transferTables();
        GeneratorRunner::await(OutcomeUnknown::transfer($this->db, "op-1", "a", "b", 50));
        try{
            GeneratorRunner::await(OutcomeUnknown::transfer($this->db, "op-1", "a", "b", 50));
            self::fail("expected a unique violation");
        }catch(SqlException $e){
            self::assertTrue($e->isUniqueViolation());
        }
        self::assertSame([50, 150], $this->walletCoins());
    }

    public function testTheShutdownSnippetLogsWhatCloseThrowsAndStaysQuietOtherwise() : void{
        $logger = new class extends SimpleLogger{
            /** @var list<string> */
            public array $errors = [];

            public function log($level, $message){
                if($level === "error"){
                    $this->errors[] = (string) $message;
                }
            }
        };
        GeneratorRunner::await($this->db->raw("CREATE TABLE snippet_players (uuid VARCHAR(36) PRIMARY KEY, coins INTEGER NOT NULL)")->run());
        $repo = $this->db->entities(PlayerRow::class);
        $first = new PlayerRow();
        $first->uuid = "u-1";
        $repo->persist($first);
        GeneratorRunner::await($repo->flush());
        $clash = new PlayerRow();
        $clash->uuid = "u-1";
        $repo->persist($clash);

        //close() flushes the entity that the database rejects: it throws, and the snippet turns that into a log line
        (new Shutdown($this->db, $logger))->disable();
        self::assertCount(1, $logger->errors);
        self::assertStringStartsWith("Not everything was saved: ", $logger->errors[0]);

        //a second close() does nothing
        (new Shutdown($this->db, $logger))->disable();
        self::assertCount(1, $logger->errors);
    }

    // ---- docs/multi-server.md ----

    public function testLoadOrCreateCreatesTheRowWhenNoServerHasIt() : void{
        $repo = $this->playerTable();
        $created = GeneratorRunner::await(LoadOrCreate::load($repo, "u-1"));
        self::assertInstanceOf(PlayerRow::class, $created);
        self::assertSame(0, $created->coins);
        self::assertTrue($repo->isPersisted($created));
        self::assertSame(1, GeneratorRunner::await($repo->count()));
    }

    public function testLoadOrCreateReturnsTheRowThatTheOtherServerInsertedFirst() : void{
        $repo = $this->playerTable();
        //another server inserts the row after findOrCreate() found none and before the INSERT of save() runs
        $this->driver->otherServerInsertsBeforeTheNextInsert("INSERT INTO snippet_players (uuid, coins) VALUES ('u-1', 7)");
        $found = GeneratorRunner::await(LoadOrCreate::load($repo, "u-1"));
        self::assertInstanceOf(PlayerRow::class, $found);
        self::assertSame(7, $found->coins);
        self::assertSame("u-1", $found->uuid);
        self::assertTrue($repo->isPersisted($found));
        self::assertSame(1, GeneratorRunner::await($repo->count()));
    }

    // ---- docs/getting-started.md ----

    public function testACommandChangesCoinsOfALoadedRowAndOfANewOne() : void{
        $repo = $this->playerTable();
        // a player who is not in the table yet gets a row; one whose row is loaded keeps the same object
        self::assertSame(5, GeneratorRunner::await(GiveCoins::give($repo, "u-1", 5)));
        $loaded = GeneratorRunner::await($repo->findOrCreate(["uuid" => "u-1"]));
        self::assertInstanceOf(PlayerRow::class, $loaded);
        self::assertSame(12, GeneratorRunner::await(GiveCoins::give($repo, "u-1", 7)));
        self::assertSame(12, $loaded->coins);
        self::assertSame(12, GeneratorRunner::await($this->db->raw("SELECT coins FROM snippet_players WHERE uuid = 'u-1'")->fetchValue()));
        self::assertSame(1, GeneratorRunner::await($repo->count()));
    }

    // ---- docs/security.md ----

    public function testHostileTextIsDataInTheSafeSearch() : void{
        $users = $this->users();
        foreach(["q%b", "qbc", "q_c", "100%"] as $name){
            GeneratorRunner::await($this->db->raw("INSERT INTO users (name, coins) VALUES (?, 1)", [$name])->run());
        }
        //"%" and "_" in the typed text match themselves, not "anything"
        self::assertSame(["q%b"], GeneratorRunner::await(SafeSearch::byPrefix($this->db, $users, "q%", "name")));
        self::assertSame(["q_c"], GeneratorRunner::await(SafeSearch::byPrefix($this->db, $users, "q_", "name")));
        self::assertSame(["q%b", "q_c", "qbc"], GeneratorRunner::await(SafeSearch::byPrefix($this->db, $users, "q", "name")));
        //a quote and a statement end are only characters of the value
        self::assertSame([], GeneratorRunner::await(SafeSearch::byPrefix($this->db, $users, "'; DROP TABLE users; --", "name")));
        self::assertSame([], GeneratorRunner::await(SafeSearch::byPrefix($this->db, $users, "x' OR '1'='1", "coins")));
        self::assertSame(6, GeneratorRunner::await($this->db->raw("SELECT COUNT(*) FROM users")->fetchValue()));
    }

    public function testAnIdentifierThatThePlayerPickedIsRefusedBeforeAnythingIsSent() : void{
        $users = $this->users();
        $this->expectException(InvalidArgumentException::class);
        GeneratorRunner::await(SafeSearch::byPrefix($this->db, $users, "a", "name; DROP TABLE users"));
    }

    public function testInterpolatedRawSqlIsTheDangerAndABoundParameterIsNot() : void{
        $users = $this->users();
        $typed = "x' OR '1'='1";
        //the unsafe form from docs/security.md: the quote ends the string and the condition is always true
        $unsafe = GeneratorRunner::await($this->db->raw("SELECT name FROM users WHERE name = '" . $typed . "'")->fetchAll());
        self::assertCount(2, is_array($unsafe) ? $unsafe : []);
        //the same text as a parameter is only a name that nobody has
        $safe = GeneratorRunner::await($this->db->raw("SELECT name FROM users WHERE name = ?", [$typed])->fetchAll());
        self::assertSame([], $safe);
        //a list expands to one placeholder for each value
        $query = $this->db->raw("SELECT name FROM users WHERE name IN :names", ["names" => ["Steve", "x') OR 1=1 --"]]);
        self::assertSame("SELECT name FROM users WHERE name IN (?, ?)", $query->getSql());
        self::assertSame(["Steve", "x') OR 1=1 --"], $query->getParams());
    }

    // ---- docs/schema.md ----

    public function testTheMigrationStepThatAddsAColumnOnlyWhenItIsMissingCanRunTwice() : void{
        GeneratorRunner::await($this->db->raw("CREATE TABLE homes (owner VARCHAR(36) NOT NULL, name VARCHAR(32) NOT NULL)")->run());
        $step = SafeMigration::addWorldColumn(...);
        GeneratorRunner::await($this->db->transaction($step));
        //the second run is the one after a crash that lost the record of the step: it finds the column and does nothing
        GeneratorRunner::await($this->db->transaction($step));
        $names = GeneratorRunner::await($this->db->raw("SELECT name FROM pragma_table_info('homes')")->fetchAll());
        self::assertSame([["name" => "owner"], ["name" => "name"], ["name" => "world"]], $names);
        // and through migrate(): the plain ALTER of a naive step would fail here with "duplicate column name"
        self::assertSame(1, GeneratorRunner::await($this->db->migrate("homes", [1 => $step])));
    }

    // ---- the pages show the snippets as they are ----

    /** @return array<string, array{string, string, string}> page, snippet file, region */
    public static function embedded() : array{
        return [
            "retry loop" => ["docs/transactions.md", "RetryTransaction.php", "retry"],
            "move" => ["docs/transactions.md", "CoinTransactions.php", "move"],
            "spend" => ["docs/transactions.md", "CoinTransactions.php", "spend"],
            "transfer recipe" => ["docs/errors.md", "OutcomeUnknown.php", "transfer"],
            "shutdown" => ["docs/errors.md", "Shutdown.php", "shutdown"],
            "findOrCreate recovery" => ["docs/multi-server.md", "LoadOrCreate.php", "load"],
            "coins from a command" => ["docs/getting-started.md", "GiveCoins.php", "give"],
            "safe migration step" => ["docs/schema.md", "SafeMigration.php", "addColumn"],
            "safe search" => ["docs/security.md", "SafeSearch.php", "search"],
        ];
    }

    #[DataProvider("embedded")]
    public function testThePageShowsTheMarkedRegionAsItIs(string $page, string $file, string $region) : void{
        $text = file_get_contents(dirname(__DIR__, 2) . "/" . $page);
        self::assertIsString($text);
        $source = file_get_contents(__DIR__ . "/snippets/" . $file);
        self::assertIsString($source);
        $shown = self::region($source, $region);
        self::assertStringContainsString($shown, $text, "$page no longer shows the region \"$region\" of $file as it is");
    }

    /** The lines between `//# begin name` and `//# end name`, without the indentation of the first line. */
    private static function region(string $source, string $name) : string{
        $lines = explode("\n", $source);
        $inside = false;
        $kept = [];
        foreach($lines as $line){
            if(trim($line) === "//# end " . $name){
                break;
            }
            if($inside){
                $kept[] = $line;
            }elseif(trim($line) === "//# begin " . $name){
                $inside = true;
            }
        }
        self::assertNotSame([], $kept, "region $name is empty or missing");
        $indent = strlen($kept[0]) - strlen(ltrim($kept[0]));
        return implode("\n", array_map(static fn(string $line) : string => substr($line, min($indent, strlen($line) - strlen(ltrim($line)))), $kept));
    }

    // ---- helpers ----

    /** @return EntityRepository<PlayerRow> */
    private function playerTable() : EntityRepository{
        $repo = $this->db->entities(PlayerRow::class);
        GeneratorRunner::await($repo->createTable());
        return $repo;
    }

    private function users() : Users{
        $users = new Users();
        GeneratorRunner::await($this->db->createMissing($users));
        GeneratorRunner::await($this->db->raw("INSERT INTO users (name, coins) VALUES ('Steve', 150), ('Alex', 200)")->run());
        return $users;
    }

    /** @return list<int> the coins of Steve and Alex */
    private function coins() : array{
        return [$this->coinsOf("Steve"), $this->coinsOf("Alex")];
    }

    private function coinsOf(string $name) : int{
        $value = GeneratorRunner::await($this->db->raw("SELECT coins FROM users WHERE name = ?", [$name])->fetchValue());
        return is_int($value) ? $value : -1;
    }

    private function transferTables() : void{
        GeneratorRunner::await($this->db->raw("CREATE TABLE wallets (owner VARCHAR(36) PRIMARY KEY, coins INTEGER NOT NULL)")->run());
        GeneratorRunner::await($this->db->raw(
            "CREATE TABLE transfers (id VARCHAR(36) PRIMARY KEY, source VARCHAR(36) NOT NULL, target VARCHAR(36) NOT NULL, amount INTEGER NOT NULL)"
        )->run());
        GeneratorRunner::await($this->db->raw("INSERT INTO wallets (owner, coins) VALUES ('a', 100), ('b', 100)")->run());
    }

    /** @return list<int> the coins of the wallets a and b */
    private function walletCoins() : array{
        $rows = GeneratorRunner::await($this->db->raw("SELECT coins FROM wallets ORDER BY owner")->fetchAll());
        $coins = [];
        foreach(is_array($rows) ? $rows : [] as $row){
            $value = is_array($row) ? ($row["coins"] ?? null) : null;
            $coins[] = is_int($value) ? $value : -1;
        }
        return $coins;
    }

    private function transferRows(string $operation) : int{
        $value = GeneratorRunner::await($this->db->raw("SELECT COUNT(*) FROM transfers WHERE id = ?", [$operation])->fetchValue());
        return is_int($value) ? $value : -1;
    }
}
