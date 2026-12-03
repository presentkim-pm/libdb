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
