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
use kim\present\libdb\DatabaseConfig;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\SkippedWithMessageException;

/**
 * Opens the database that the tests run on. It is an in-memory SQLite database unless the environment says
 * `LIBDB_TEST_DIALECT=mysql`, in which case it is the MySQL server described by the `LIBDB_MYSQL_*` variables
 * (host, user, password, schema, port). A MySQL schema is emptied before every test.
 */
final class TestDatabase{
    private function __construct(){}

    /** Whether the tests of this run use MySQL. */
    public static function isMysql() : bool{
        return getenv("LIBDB_TEST_DIALECT") === "mysql";
    }

    /** Opens a direct-mode database on the dialect of this run, with no tables in it. */
    public static function open() : Database{
        return self::openFile(":memory:", true);
    }

    /**
     * Opens a database that survives being closed: the SQLite file, or the MySQL schema of this run (the file is not
     * used there). Pass $clean to start without tables, and false to reopen what an earlier connection left.
     */
    public static function openFile(string $file, bool $clean) : Database{
        if(!self::isMysql()){
            return Database::createDirect(DatabaseConfig::sqlite($file));
        }
        if(!extension_loaded("mysqli")){
            throw new SkippedWithMessageException("ext-mysqli is not available");
        }
        $db = Database::createDirect(self::mysqlConfig());
        if(!$clean){
            return $db;
        }
        GeneratorRunner::await($db->raw("SET FOREIGN_KEY_CHECKS = 0")->run());
        $tables = GeneratorRunner::await($db->raw("SHOW TABLES")->fetchAll());
        Assert::assertIsArray($tables);
        foreach($tables as $row){
            $name = is_array($row) ? (array_values($row)[0] ?? null) : null;
            if(is_string($name)){
                GeneratorRunner::await($db->raw("DROP TABLE IF EXISTS `" . str_replace("`", "``", $name) . "`")->run());
            }
        }
        GeneratorRunner::await($db->raw("SET FOREIGN_KEY_CHECKS = 1")->run());
        return $db;
    }

    /** The config of the MySQL server of this run, from the LIBDB_MYSQL_* variables. */
    public static function mysqlConfig() : DatabaseConfig{
        return DatabaseConfig::mysql(
            host: self::env("LIBDB_MYSQL_HOST", "127.0.0.1"),
            username: self::env("LIBDB_MYSQL_USER", "root"),
            password: self::env("LIBDB_MYSQL_PASSWORD", ""),
            schema: self::env("LIBDB_MYSQL_SCHEMA", "libdb_test"),
            port: (int) self::env("LIBDB_MYSQL_PORT", "3306")
        );
    }

    /** Skips the running test when this run uses MySQL, for tests that depend on SQLite behavior. */
    public static function skipOnMysql(string $reason) : void{
        if(self::isMysql()){
            throw new SkippedWithMessageException("SQLite only: " . $reason);
        }
    }

    private static function env(string $name, string $default) : string{
        $value = getenv($name);
        return $value === false || $value === "" ? $default : $value;
    }
}
