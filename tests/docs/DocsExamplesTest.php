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

use coinshomes\Home;
use coinshomes\PlayerData;
use migrated\EntityHomes;
use migrated\MigratedHome;
use migrated\NamedHomes;
use kim\present\libdb\Database;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\SchemaMismatchException;
use kim\present\libdb\tests\GeneratorRunner;
use kim\present\libdb\tests\TestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks the entities of the example plugins that the documentation shows: the plugins themselves are analysed by
 * PHPStan with the rest of the tests, the recipes the docs describe run here, and the pages must show the files as
 * they are. Short snippets on the other pages are not covered.
 */
#[Group("mysql")]
final class DocsExamplesTest extends TestCase{
    private Database $db;

    public static function setUpBeforeClass() : void{
        require_once __DIR__ . "/coinshomes/src/coinshomes/PlayerData.php";
        require_once __DIR__ . "/coinshomes/src/coinshomes/Home.php";
        require_once __DIR__ . "/migrated/src/migrated/MigratedHome.php";
        require_once __DIR__ . "/migrated/src/migrated/NamedHomes.php";
        require_once __DIR__ . "/migrated/src/migrated/EntityHomes.php";
    }

    protected function setUp() : void{
        $this->db = TestDatabase::open();
        GeneratorRunner::await($this->db->entities(PlayerData::class)->createTable());
        GeneratorRunner::await($this->db->entities(Home::class)->createTable());
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testThePluginsDeclareTheirEntryPoints() : void{
        foreach(["coinshomes" => "coinshomes\\Main", "migrated" => "migrated\\Main"] as $directory => $main){
            $yml = file_get_contents(__DIR__ . "/$directory/plugin.yml");
            self::assertIsString($yml);
            self::assertStringContainsString("main: $main\n", $yml);
            self::assertFileExists(__DIR__ . "/$directory/src/" . str_replace("\\", "/", $main) . ".php");
            self::assertFileExists(__DIR__ . "/$directory/resources/config.yml");
        }
    }

    public function testPlayerDataIsLoadedChangedSavedAndEvicted() : void{
        $repo = $this->db->entities(PlayerData::class);
        $data = GeneratorRunner::await($repo->findOrCreate(["uuid" => "u-1"]));
        self::assertInstanceOf(PlayerData::class, $data);
        self::assertSame("u-1", $data->uuid);
        self::assertSame(0, $data->coins);
        $data->coins += 10;
        GeneratorRunner::await($repo->save($data));
        self::assertTrue($repo->evict($data));

        $again = GeneratorRunner::await($repo->findOrCreate(["uuid" => "u-1"]));
        self::assertInstanceOf(PlayerData::class, $again);
        self::assertNotSame($data, $again);
        self::assertSame(10, $again->coins);
    }

    public function testEveryBrokenBlockEarnsACoinThatSurvivesTheQuit() : void{
        // what onBlockBreak() and onQuit() of the example plugin do: add 1, forget the row without evict(), the end of
        // the tick (here: flush) still writes it
        $repo = $this->db->entities(PlayerData::class);
        $data = GeneratorRunner::await($repo->findOrCreate(["uuid" => "u-2"]));
        self::assertInstanceOf(PlayerData::class, $data);
        for($i = 0; $i < 3; ++$i){
            $data->coins += 1;
        }
        $uuid = $data->uuid;
        unset($data);
        GeneratorRunner::await($repo->flush());

        $again = GeneratorRunner::await($repo->findOrCreate(["uuid" => $uuid]));
        self::assertInstanceOf(PlayerData::class, $again);
        self::assertSame(3, $again->coins);
    }

    public function testAHomeIsOneRowPerOwnerAndName() : void{
        // also what the /homes snippet of docs/getting-started.md does (findBy with orderBy)
        $repo = $this->db->entities(Home::class);
        $base = GeneratorRunner::await($repo->findOrCreate(["owner" => "u-1", "name" => "base"]));
        $mine = GeneratorRunner::await($repo->findOrCreate(["owner" => "u-1", "name" => "mine"]));
        $other = GeneratorRunner::await($repo->findOrCreate(["owner" => "u-2", "name" => "base"]));
        self::assertInstanceOf(Home::class, $base);
        self::assertInstanceOf(Home::class, $mine);
        self::assertInstanceOf(Home::class, $other);
        $mine->x = 5.5;
        GeneratorRunner::await($repo->flush());

        $found = GeneratorRunner::await($repo->findBy(["owner" => "u-1"], orderBy: ["name" => "ASC"]));
        self::assertIsArray($found);
        $homes = [];
        foreach($found as $home){
            self::assertInstanceOf(Home::class, $home);
            $homes[] = $home;
        }
        self::assertSame(["base", "mine"], array_map(static fn(Home $home) : string => $home->name, $homes));
        self::assertSame(5.5, $homes[1]->x);
        self::assertSame("world", $homes[0]->world);

        // asking again for a home that exists gives that row, not a second one
        self::assertSame($base, GeneratorRunner::await($repo->findOrCreate(["owner" => "u-1", "name" => "base"])));
        self::assertSame(3, GeneratorRunner::await($repo->count()));
    }

    public function testDeletingAHomeByOwnerAndNameReportsHowManyWereDeleted() : void{
        // what /delhome of the example plugin does
        $repo = $this->db->entities(Home::class);
        GeneratorRunner::await($repo->findOrCreate(["owner" => "u-1", "name" => "base"]));
        GeneratorRunner::await($repo->findOrCreate(["owner" => "u-1", "name" => "mine"]));

        self::assertSame(1, GeneratorRunner::await($repo->deleteBy(["owner" => "u-1", "name" => "base"])));
        self::assertSame(0, GeneratorRunner::await($repo->deleteBy(["owner" => "u-1", "name" => "base"])));
        self::assertSame(1, GeneratorRunner::await($repo->count()));
    }

    public function testAnotherServerWinningTheRaceIsAUniqueViolation() : void{
        // what docs/multi-server.md shows: findOrCreate saw no row, then another server inserted it first
        $repo = $this->db->entities(Home::class);
        $mine = new Home();
        $mine->owner = "u-1";
        $mine->name = "base";
        GeneratorRunner::await($this->db->raw(
            "INSERT INTO homes (owner, name, world, x, y, z) VALUES ('u-1', 'base', 'nether', 1, 2, 3)"
        )->run());

        try{
            GeneratorRunner::await($repo->add($mine));
            self::fail("The duplicate was accepted");
        }catch(EntityFlushException $e){
            self::assertTrue($e->isUniqueViolation());
            self::assertSame([$mine], $e->getDroppedEntities());
        }
        self::assertFalse($repo->isManaged($mine));

        $winner = GeneratorRunner::await($repo->findOneBy(["owner" => "u-1", "name" => "base"]));
        self::assertInstanceOf(Home::class, $winner);
        self::assertSame("nether", $winner->world);
    }

    public function testFindOrCreateThenSaveReportsTheViolationToo() : void{
        // the recipe of docs/multi-server.md: findOrCreate saw no row, another server inserted it, then save() runs
        $repo = $this->db->entities(Home::class);
        $mine = GeneratorRunner::await($repo->findOrCreate(["owner" => "u-1", "name" => "base"]));
        self::assertInstanceOf(Home::class, $mine);
        GeneratorRunner::await($this->db->raw(
            "INSERT INTO homes (owner, name, world, x, y, z) VALUES ('u-1', 'base', 'nether', 1, 2, 3)"
        )->run());

        try{
            GeneratorRunner::await($repo->save($mine));
            self::fail("The duplicate was accepted");
        }catch(EntityFlushException $e){
            self::assertTrue($e->isUniqueViolation());
        }
        self::assertFalse($repo->isManaged($mine));
        $winner = GeneratorRunner::await($repo->findOneBy(["owner" => "u-1", "name" => "base"]));
        self::assertInstanceOf(Home::class, $winner);
        self::assertNotSame($mine, $winner);
        self::assertSame("nether", $winner->world);
    }

    public function testAnAdditiveChangeIsHandledAtStartup() : void{
        if(TestDatabase::isMysql()){
            self::markTestSkipped("The old table is written in SQLite SQL");
        }
        // what docs/schema.md shows: an old table that lacks a column with a default
        GeneratorRunner::await($this->db->raw("DROP TABLE homes")->run());
        GeneratorRunner::await($this->db->raw(
            "CREATE TABLE homes (id INTEGER PRIMARY KEY AUTOINCREMENT, owner VARCHAR(36) NOT NULL, "
            . "name VARCHAR(32) NOT NULL, x DOUBLE NOT NULL DEFAULT 0, y DOUBLE NOT NULL DEFAULT 0, z DOUBLE NOT NULL DEFAULT 0)"
        )->run());
        $repo = $this->db->entities(Home::class);

        try{
            GeneratorRunner::await($repo->createTable());
            self::fail("The missing column was not noticed");
        }catch(SchemaMismatchException $e){
            self::assertSame(["world"], $e->getMissingColumns());
            self::assertSame([], $e->getExtraColumns());
        }
        self::assertSame(["world"], GeneratorRunner::await($repo->addMissingColumns()));
        GeneratorRunner::await($repo->createTable()); // passes now
    }

    public function testTheMigratedHomesWorkWithQueryFilesAndWithEntities() : void{
        // docs/libasynql.md: the same operations, once with the libasynql query files and once with an entity
        $dialect = TestDatabase::isMysql() ? "mysql" : "sqlite";
        $this->db->loadQueries([$dialect => (string) file_get_contents(__DIR__ . "/migrated/resources/$dialect.sql")]);
        $named = new NamedHomes($this->db);
        $entities = new EntityHomes($this->db);
        GeneratorRunner::await($named->init());
        GeneratorRunner::await($entities->init());

        GeneratorRunner::await($named->set("u-1", "base", "nether", 1.5, 2.0, 3.0));
        GeneratorRunner::await($named->set("u-1", "base", "world", 4.0, 5.0, 6.0)); // replaces the row
        self::assertSame(
            ["world" => "world", "x" => 4.0, "y" => 5.0, "z" => 6.0],
            GeneratorRunner::await($named->get("u-1", "base"))
        );
        self::assertNull(GeneratorRunner::await($named->get("u-1", "other")));

        GeneratorRunner::await($entities->set("u-1", "base", "nether", 1.5, 2.0, 3.0));
        GeneratorRunner::await($entities->set("u-1", "base", "world", 4.0, 5.0, 6.0));
        $home = GeneratorRunner::await($entities->get("u-1", "base"));
        self::assertInstanceOf(MigratedHome::class, $home);
        self::assertSame(["world", 4.0, 5.0, 6.0], [$home->world, $home->x, $home->y, $home->z]);
        self::assertNull(GeneratorRunner::await($entities->get("u-1", "other")));
        self::assertSame(1, GeneratorRunner::await($this->db->entities(MigratedHome::class)->count()));
    }

    /** @return array<string, array{string, list<string>}> page => the files that it shows whole */
    public static function shownFiles() : array{
        return [
            "docs/libasynql.md" => ["docs/libasynql.md", [
                "migrated/resources/sqlite.sql",
                "migrated/src/migrated/NamedHomes.php",
                "migrated/src/migrated/MigratedHome.php",
                "migrated/src/migrated/EntityHomes.php",
                "migrated/src/migrated/Main.php",
            ]],
            "docs/getting-started.md" => ["docs/getting-started.md", [
                "coinshomes/plugin.yml",
                "coinshomes/resources/config.yml",
                "coinshomes/src/coinshomes/PlayerData.php",
                "coinshomes/src/coinshomes/Home.php",
                "coinshomes/src/coinshomes/Main.php",
                "packaging/build.php",
                "packaging/scoper.inc.php",
            ]],
        ];
    }

    /**
     * @param list<string> $files
     */
    #[DataProvider("shownFiles")]
    public function testThePagesShowTheTestedFiles(string $page, array $files) : void{
        $text = file_get_contents(dirname(__DIR__, 2) . "/" . $page);
        self::assertIsString($text);
        foreach($files as $file){
            $source = file_get_contents(__DIR__ . "/" . $file);
            self::assertIsString($source);
            // the page shows the whole file, from the opening tag on, so that it can be copied as it is
            $shown = trim($source);
            if(str_ends_with($file, ".php")){
                self::assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n", $source, "$file lacks the opening lines");
            }
            self::assertStringContainsString($shown, $text, "$page no longer shows $file as it is");
        }
    }
}
