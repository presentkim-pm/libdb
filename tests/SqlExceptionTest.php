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

use kim\present\libdb\CompiledQuery;
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\driver\SqliteDriver;
use kim\present\libdb\QueryMode;
use kim\present\libdb\SqlException;
use PHPUnit\Framework\TestCase;

final class SqlExceptionTest extends TestCase{
    public function testSqliteCodes() : void{
        self::assertTrue(SqlException::fromSqlite("busy", "x", 5)->isTransient());
        self::assertTrue(SqlException::fromSqlite("locked", "x", 6)->isTransient());
        self::assertTrue(SqlException::fromSqlite("busy snapshot", "x", 517)->isTransient());
        self::assertFalse(SqlException::fromSqlite("constraint", "x", 19)->isTransient());
    }

    public function testMysqlCodes() : void{
        foreach([1205, 1213, 2006, 2002, 2003, 1040, 1053, 4031, 3024] as $code){
            self::assertTrue(SqlException::fromMysql("m", "x", $code)->isTransient(), (string) $code);
        }
        self::assertFalse(SqlException::fromMysql("dup", "x", 1062)->isTransient());
        $unknown = SqlException::fromMysql("lost", "x", 2013, null, true);
        self::assertTrue($unknown->isOutcomeUnknown());
        self::assertFalse($unknown->isTransient());
        self::assertTrue(SqlException::fromMysql("lost", "SELECT 1", 2013)->isTransient());
        self::assertTrue(SqlException::workerUnavailable("gone")->isTransient());
    }

    public function testSqliteDriverFillsErrorCode() : void{
        $driver = new SqliteDriver(":memory:");
        $driver->execute(new CompiledQuery("CREATE TABLE t (id INTEGER PRIMARY KEY)", [], QueryMode::GENERIC));
        $driver->execute(new CompiledQuery("INSERT INTO t (id) VALUES (1)", [], QueryMode::INSERT));
        try{
            $driver->execute(new CompiledQuery("INSERT INTO t (id) VALUES (1)", [], QueryMode::INSERT));
            self::fail("expected a constraint violation");
        }catch(SqlException $e){
            self::assertSame(19, $e->getErrorCode());
            self::assertFalse($e->isTransient());
            self::assertFalse($e->isOutcomeUnknown());
        }
        $driver->close();
    }

    public function testIsUniqueViolation() : void{
        self::assertTrue(SqlException::fromSqlite("UNIQUE constraint failed: t.id", "x", 2067)->isUniqueViolation());
        self::assertTrue(SqlException::fromSqlite("PRIMARY KEY must be unique", "x", 1555)->isUniqueViolation());
        self::assertTrue(SqlException::fromSqlite("UNIQUE constraint failed: t.name", "x", 19)->isUniqueViolation());
        self::assertFalse(SqlException::fromSqlite("NOT NULL constraint failed: t.name", "x", 19)->isUniqueViolation());
        self::assertFalse(SqlException::fromSqlite("FOREIGN KEY constraint failed", "x", 787)->isUniqueViolation());
        self::assertTrue(SqlException::fromMysql("Duplicate entry 'a' for key 'name'", "x", 1062)->isUniqueViolation());
        self::assertFalse(SqlException::fromMysql("Cannot be null", "x", 1048)->isUniqueViolation());
        self::assertFalse(SqlException::workerUnavailable("gone")->isUniqueViolation());
    }

    public function testRealUniqueViolationOnSqlite() : void{
        $db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        try{
            GeneratorRunner::await($db->raw("CREATE TABLE t (name TEXT UNIQUE, n INTEGER NOT NULL)")->run());
            GeneratorRunner::await($db->raw("INSERT INTO t (name, n) VALUES ('a', 1)")->run());
            try{
                GeneratorRunner::await($db->raw("INSERT INTO t (name, n) VALUES ('a', 1)")->run());
                self::fail("expected a violation");
            }catch(SqlException $e){
                self::assertTrue($e->isUniqueViolation());
            }
            try{
                GeneratorRunner::await($db->raw("INSERT INTO t (name, n) VALUES ('b', NULL)")->run());
                self::fail("expected a violation");
            }catch(SqlException $e){
                self::assertFalse($e->isUniqueViolation());
            }
        }finally{
            $db->close();
        }
    }

    public function testEveryFailureIsADatabaseException() : void{
        $db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        $db->close();
        try{
            GeneratorRunner::await($db->raw("SELECT 1")->fetchAll());
            self::fail("expected a failure");
        }catch(DatabaseException $e){
            self::assertInstanceOf(DatabaseClosedException::class, $e);
        }
        try{
            GeneratorRunner::await($db->raw("SELEC 1")->fetchAll());
        }catch(DatabaseException $e){
            self::assertInstanceOf(DatabaseClosedException::class, $e);
        }
    }
}
