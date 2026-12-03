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

use InvalidArgumentException;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\DialectType;
use kim\present\libdb\MysqlSsl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase{
    public function testSqliteFileIsResolvedAgainstDataFolder() : void{
        $config = DatabaseConfig::fromArray(["type" => "sqlite", "sqlite" => ["file" => "db.sqlite"]], "/data/");
        self::assertSame(DialectType::SQLITE, $config->type);
        self::assertSame("/data" . DIRECTORY_SEPARATOR . "db.sqlite", $config->file);
        self::assertSame(1, $config->workers);
    }

    public function testSqliteDefaultsAndAbsolutePaths() : void{
        self::assertSame("/data" . DIRECTORY_SEPARATOR . "data.sqlite", DatabaseConfig::fromArray(["type" => "SQLite"], "/data")->file);
        self::assertSame(":memory:", DatabaseConfig::fromArray(["type" => "sqlite", "sqlite" => ["file" => ":memory:"]], "/data")->file);
        self::assertSame("/abs/x.db", DatabaseConfig::fromArray(["type" => "sqlite", "sqlite" => ["file" => "/abs/x.db"]], "/data")->file);
    }

    public function testMysqlSection() : void{
        $config = DatabaseConfig::fromArray([
            "type" => "mysql",
            "mysql" => ["host" => "db", "username" => "u", "password" => "1234", "schema" => "s", "port" => 3307],
            "worker-limit" => 4
        ], "/data");
        self::assertSame(DialectType::MYSQL, $config->type);
        self::assertSame("db", $config->host);
        self::assertSame("1234", $config->password);
        self::assertSame(3307, $config->port);
        self::assertSame(4, $config->workers);
    }

    public function testTypeAliasesOfLibasynql() : void{
        foreach(["sqlite3", "sq3", "SQLite"] as $alias){
            self::assertSame(DialectType::SQLITE, DatabaseConfig::fromArray(["type" => $alias], "/data")->type, $alias);
        }
        $mysql = ["schema" => "s"];
        self::assertSame(DialectType::MYSQL, DatabaseConfig::fromArray(["type" => "mysqli", "mysql" => $mysql], "/data")->type);
    }

    public function testMysqlNetworkOptionsHaveSafeDefaults() : void{
        $config = DatabaseConfig::fromArray(["type" => "mysql", "mysql" => ["schema" => "s"]], "/data");
        self::assertSame(5, $config->connectTimeout);
        self::assertSame(60, $config->readTimeout);
        self::assertSame("", $config->socket);
        self::assertNull($config->ssl);
        self::assertSame([], $config->initCommands);
        self::assertFalse($config->debugLog);
    }

    public function testTheDefaultReadTimeoutIsLongerThanTheDefaultLockWaitOfMysql() : void{
        //innodb_lock_wait_timeout is 50 seconds by default: a lock wait must end as the transient error 1205 first
        $config = DatabaseConfig::fromArray(["type" => "mysql", "mysql" => ["schema" => "s"]], "/data");
        self::assertGreaterThan(50, $config->readTimeout);
    }

    public function testMysqlNetworkOptionsAreRead() : void{
        $config = DatabaseConfig::fromArray([
            "type" => "mysql",
            "debug-log" => true,
            "mysql" => [
                "schema" => "s",
                "socket" => "/run/mysqld/mysqld.sock",
                "connect-timeout" => 2,
                "read-timeout" => 0,
                "ssl" => ["ca" => "/etc/ca.pem", "cert" => "/etc/c.pem", "key" => "/etc/k.pem", "verify" => false],
                "init-commands" => ["SET time_zone = '+00:00'", "SET NAMES utf8mb4"]
            ]
        ], "/data");
        self::assertSame(2, $config->connectTimeout);
        self::assertSame(0, $config->readTimeout);
        self::assertSame("/run/mysqld/mysqld.sock", $config->socket);
        self::assertEquals(new MysqlSsl("/etc/ca.pem", "/etc/c.pem", "/etc/k.pem", false), $config->ssl);
        self::assertSame(["SET time_zone = '+00:00'", "SET NAMES utf8mb4"], $config->initCommands);
        self::assertTrue($config->debugLog);
        self::assertEquals($config, DatabaseConfig::fromSerialized($config->toSerialized()));

        $plain = DatabaseConfig::fromArray(["type" => "mysql", "mysql" => ["schema" => "s", "ssl" => true]], "/data");
        self::assertEquals(new MysqlSsl(), $plain->ssl);
        //`ssl: true` verifies the certificate against the system CAs: verify is on and no CA file is named
        self::assertNotNull($plain->ssl);
        self::assertTrue($plain->ssl->verify);
        self::assertSame("", $plain->ssl->ca);
        //a section without `verify` verifies as well, only an explicit false turns it off
        $section = DatabaseConfig::fromArray(["type" => "mysql", "mysql" => ["schema" => "s", "ssl" => ["ca" => "/etc/ca.pem"]]], "/data");
        self::assertTrue($section->ssl?->verify);
        self::assertEquals($plain, DatabaseConfig::fromSerialized($plain->toSerialized()));
    }

    public function testPasswordIsHiddenFromDebugOutput() : void{
        $config = DatabaseConfig::mysql("h", "u", "hunter2", "s");
        self::assertStringNotContainsString("hunter2", print_r($config, true));
        self::assertStringNotContainsString("hunter2", var_export($config->__debugInfo(), true));
    }

    public function testQueueLimit() : void{
        self::assertSame(10000, DatabaseConfig::sqlite("x.db")->queueLimit);
        $config = DatabaseConfig::fromArray(["type" => "sqlite", "queue-limit" => 5], "/data");
        self::assertSame(5, $config->queueLimit);
        self::assertSame(5, DatabaseConfig::fromSerialized($config->toSerialized())->queueLimit);
    }

    public function testSqliteFileCannotEscapeTheDataFolder() : void{
        self::assertSame(
            "/data" . DIRECTORY_SEPARATOR . "a/../b.db",
            DatabaseConfig::fromArray(["type" => "sqlite", "sqlite" => ["file" => "a/../b.db"]], "/data")->file
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("sqlite.file must stay inside");
        DatabaseConfig::fromArray(["type" => "sqlite", "sqlite" => ["file" => "x/../../b.db"]], "/data");
    }

    public function testMissingSectionNamesTheSection() : void{
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("database section");
        DatabaseConfig::fromArray(null, "/data");
    }

    public function testUnknownKeysAreListedWithTheirPath() : void{
        self::assertSame([], DatabaseConfig::unknownKeys(["type" => "sqlite", "sqlite" => ["file" => "a"]]));
        self::assertSame([], DatabaseConfig::unknownKeys(null));
        self::assertSame(
            ["worker-limt", "mysql.hots", "mysql.ssl.verfy"],
            DatabaseConfig::unknownKeys([
                "type" => "MySQLi",
                "worker-limt" => 4,
                "worker-limit" => 4,
                "sqlite" => ["anything" => 1],
                "mysql" => ["schema" => "s", "hots" => "x", "ssl" => ["ca" => "c", "verfy" => false]]
            ])
        );
        self::assertSame(["sqlite.path"], DatabaseConfig::unknownKeys(["type" => "sq3", "sqlite" => ["path" => "x"]]));
    }

    public function testSerializationRoundTrip() : void{
        foreach([DatabaseConfig::sqlite("x.db"), DatabaseConfig::mysql("h", "u", "p", "s", 3310, 3)] as $config){
            self::assertEquals($config, DatabaseConfig::fromSerialized($config->toSerialized()));
        }
    }

    /** @param array<mixed> $data */
    #[DataProvider("invalidConfigs")]
    public function testInvalidConfigNamesTheKey(array $data, string $message) : void{
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        DatabaseConfig::fromArray($data, "/data");
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function invalidConfigs() : iterable{
        yield "numeric password" => [
            ["type" => "mysql", "mysql" => ["schema" => "s", "password" => 1234]],
            "mysql.password is a number"
        ];
        yield "too many workers" => [["type" => "mysql", "mysql" => ["schema" => "s"], "worker-limit" => 17], "between 1 and 16"];
        yield "bad queue limit" => [["type" => "sqlite", "queue-limit" => 0], "queue-limit must be at least 1"];
        yield "missing type" => [[], "type is required"];
        yield "unknown type" => [["type" => "oracle"], "type must be one of"];
        yield "bad file" => [["type" => "sqlite", "sqlite" => ["file" => 5]], "sqlite.file must be a string"];
        yield "missing mysql" => [["type" => "mysql"], "mysql is required"];
        yield "missing schema" => [["type" => "mysql", "mysql" => []], "mysql.schema is required"];
        yield "bad port" => [["type" => "mysql", "mysql" => ["schema" => "s", "port" => "x"]], "mysql.port must be an integer"];
        yield "bad workers" => [["type" => "mysql", "mysql" => ["schema" => "s"], "worker-limit" => "2"], "worker-limit must be an integer"];
        yield "bad connect timeout" => [["type" => "mysql", "mysql" => ["schema" => "s", "connect-timeout" => 0]], "connect-timeout"];
        yield "bad read timeout" => [["type" => "mysql", "mysql" => ["schema" => "s", "read-timeout" => -1]], "read-timeout"];
        yield "bad read timeout type" => [["type" => "mysql", "mysql" => ["schema" => "s", "read-timeout" => "5"]], "mysql.read-timeout must be an integer"];
        yield "bad ssl" => [["type" => "mysql", "mysql" => ["schema" => "s", "ssl" => "yes"]], "mysql.ssl must be"];
        yield "bad ssl verify" => [["type" => "mysql", "mysql" => ["schema" => "s", "ssl" => ["verify" => "no"]]], "mysql.ssl.verify must be true or false"];
        yield "bad init commands" => [["type" => "mysql", "mysql" => ["schema" => "s", "init-commands" => "SET x"]], "mysql.init-commands must be a list"];
        yield "empty init command" => [["type" => "mysql", "mysql" => ["schema" => "s", "init-commands" => [""]]], "mysql.init-commands.0"];
        yield "bad debug log" => [["type" => "sqlite", "debug-log" => "yes"], "debug-log must be true or false"];
        yield "zero workers" => [["type" => "mysql", "mysql" => ["schema" => "s"], "worker-limit" => 0], "worker count"];
    }
}
