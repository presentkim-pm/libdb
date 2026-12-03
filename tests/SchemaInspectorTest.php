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

use kim\present\libdb\Database;
use kim\present\libdb\schema\SchemaInspector;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SchemaMismatchException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Table drift detection and evolution; on MySQL it also covers the information_schema query. */
#[Group("mysql")]
final class SchemaInspectorTest extends TestCase{
    private Database $db;

    protected function setUp() : void{
        $this->db = TestDatabase::open();
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    public function testColumnsOfMissingAndExistingTable() : void{
        $v1 = self::table(false);
        self::assertSame([], GeneratorRunner::await(SchemaInspector::columns($this->db, $v1)));
        GeneratorRunner::await($this->db->createMissing($v1));
        self::assertSame(["id", "name"], GeneratorRunner::await(SchemaInspector::columns($this->db, $v1)));
    }

    public function testCreateMissingIsIdempotentForTheSameDefinition() : void{
        GeneratorRunner::await($this->db->createMissing(self::table(false)));
        GeneratorRunner::await($this->db->createMissing(self::table(false)));
        self::assertSame(["id", "name"], GeneratorRunner::await(SchemaInspector::columns($this->db, self::table(false))));
    }

    public function testCreateMissingReportsAMissingColumn() : void{
        GeneratorRunner::await($this->db->createMissing(self::table(false)));
        try{
            GeneratorRunner::await($this->db->createMissing(self::table(true)));
            self::fail("expected a mismatch");
        }catch(SchemaMismatchException $e){
            self::assertSame(["score"], $e->getMissingColumns());
            self::assertSame([], $e->getExtraColumns());
            self::assertSame("t_drift", $e->getTable());
            self::assertStringContainsString("score", $e->getMessage());
        }
    }

    public function testCreateMissingReportsAnExtraColumn() : void{
        GeneratorRunner::await($this->db->createMissing(self::table(true)));
        try{
            GeneratorRunner::await($this->db->createMissing(self::table(false)));
            self::fail("expected a mismatch");
        }catch(SchemaMismatchException $e){
            self::assertSame([], $e->getMissingColumns());
            self::assertSame(["score"], $e->getExtraColumns());
        }
    }

    public function testAddMissingColumnsAddsDefaultedColumnsAndKeepsRows() : void{
        GeneratorRunner::await($this->db->createMissing(self::table(false)));
        GeneratorRunner::await($this->db->raw("INSERT INTO t_drift (name) VALUES ('a')")->run());
        $added = GeneratorRunner::await(SchemaInspector::addMissingColumns($this->db, self::table(true)));
        self::assertSame(["score"], $added);
        GeneratorRunner::await($this->db->createMissing(self::table(true)));
        $row = GeneratorRunner::await($this->db->raw("SELECT score FROM t_drift")->fetchOne());
        self::assertIsArray($row);
        self::assertEquals(7, $row["score"]);
        self::assertSame([], GeneratorRunner::await(SchemaInspector::addMissingColumns($this->db, self::table(true))));
    }

    public function testAddMissingColumnsRefusesAColumnOldRowsCannotHold() : void{
        GeneratorRunner::await($this->db->createMissing(self::table(false)));
        try{
            GeneratorRunner::await(SchemaInspector::addMissingColumns($this->db, self::table(true, true)));
            self::fail("expected a refusal");
        }catch(SchemaMismatchException $e){
            self::assertSame(["required"], $e->getMissingColumns());
        }
        self::assertSame(["id", "name"], GeneratorRunner::await(SchemaInspector::columns($this->db, self::table(false))));
    }

    public function testDifferencesIsEmptyForAMatchingAndForAMissingTable() : void{
        self::assertSame([], GeneratorRunner::await(SchemaInspector::differences($this->db, self::table(false))));
        GeneratorRunner::await($this->db->createMissing(self::table(true)));
        self::assertSame([], GeneratorRunner::await(SchemaInspector::differences($this->db, self::table(true))));
    }

    public function testDifferencesReportTypeAndNullabilityWithoutThrowing() : void{
        GeneratorRunner::await($this->db->createMissing(self::typed(false)));
        // the definition changed: a number became text, a required column became optional, an optional one required
        $changed = self::typed(true);
        $found = GeneratorRunner::await(SchemaInspector::differences($this->db, $changed));
        self::assertIsArray($found);
        $byKey = [];
        foreach($found as $difference){
            self::assertIsArray($difference);
            self::assertIsString($difference["column"] ?? null);
            self::assertIsString($difference["aspect"] ?? null);
            $byKey[$difference["column"] . "/" . $difference["aspect"]] = $difference;
        }
        ksort($byKey);
        self::assertSame(["label/nullable", "qty/type", "tag/nullable"], array_keys($byKey));
        self::assertSame("NOT NULL", $byKey["tag/nullable"]["expected"]);
        self::assertSame("NULL", $byKey["tag/nullable"]["actual"]);
        self::assertSame("NULL", $byKey["label/nullable"]["expected"]);
        self::assertSame("NOT NULL", $byKey["label/nullable"]["actual"]);
        self::assertNotSame($byKey["qty/type"]["expected"], $byKey["qty/type"]["actual"]);
        // the length of "label" changed too (16 to 64): not a difference. And the name check does not throw
        GeneratorRunner::await(SchemaInspector::check($this->db, $changed));
        // the entity-free definition that created the table has no differences
        self::assertSame([], GeneratorRunner::await(SchemaInspector::differences($this->db, self::typed(false))));
    }

    public function testTheEntityRepositoryReportsDriftWithoutThrowing() : void{
        TestDatabase::skipOnMysql("the table is written in SQLite syntax");
        $users = $this->db->entities(\kim\present\libdb\tests\dsl\User::class);
        GeneratorRunner::await($users->createTable());
        $none = GeneratorRunner::await($users->schemaDifferences());
        self::assertSame([], $none);
        // the nullable column of the entity is made NOT NULL behind libdb's back
        GeneratorRunner::await($this->db->raw("DROP TABLE users")->run());
        GeneratorRunner::await($this->db->raw(
            "CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, coins TEXT NOT NULL DEFAULT '0', nick TEXT NOT NULL DEFAULT '', "
            . "active INTEGER NOT NULL DEFAULT 1, rank TEXT NOT NULL DEFAULT 'member', tags TEXT NOT NULL)"
        )->run());
        $found = GeneratorRunner::await($users->schemaDifferences());
        self::assertNotSame([], $found);
        GeneratorRunner::await($users->createTable()); // the names match: no exception
    }

    private static function typed(bool $changed) : Table{
        return new class($changed) extends Table{
            public function __construct(bool $changed){
                parent::__construct("t_typed");
                $this->integer("id")->autoIncrement()->primaryKey();
                if($changed){
                    $this->varchar("qty", 16);
                    $this->varchar("label", 64)->nullable();
                    $this->varchar("tag", 16);
                }else{
                    $this->integer("qty");
                    $this->varchar("label", 16);
                    $this->varchar("tag", 16)->nullable();
                }
            }
        };
    }

    private static function table(bool $withScore, bool $withRequired = false) : Table{
        return new class($withScore, $withRequired) extends Table{
            public function __construct(bool $withScore, bool $withRequired){
                parent::__construct("t_drift");
                $this->integer("id")->autoIncrement()->primaryKey();
                $this->varchar("name", 16);
                if($withScore){
                    $this->integer("score")->default(7);
                }
                if($withRequired){
                    $this->integer("required");
                }
            }
        };
    }
}
