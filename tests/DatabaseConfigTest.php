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
            "mysql" => ["host" => "db", "username" => "u", "password" => 1234, "schema" => "s", "port" => 3307],
            "worker-limit" => 4
        ], "/data");
        self::assertSame(DialectType::MYSQL, $config->type);
        self::assertSame("db", $config->host);
        self::assertSame("1234", $config->password);
        self::assertSame(3307, $config->port);
        self::assertSame(4, $config->workers);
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
        yield "missing type" => [[], "type is required"];
        yield "unknown type" => [["type" => "oracle"], "type must be one of"];
        yield "bad file" => [["type" => "sqlite", "sqlite" => ["file" => 5]], "sqlite.file must be a string"];
        yield "missing mysql" => [["type" => "mysql"], "mysql is required"];
        yield "missing schema" => [["type" => "mysql", "mysql" => []], "mysql.schema is required"];
        yield "bad port" => [["type" => "mysql", "mysql" => ["schema" => "s", "port" => "x"]], "mysql.port must be an integer"];
        yield "bad workers" => [["type" => "mysql", "mysql" => ["schema" => "s"], "worker-limit" => "2"], "worker-limit must be an integer"];
        yield "zero workers" => [["type" => "mysql", "mysql" => ["schema" => "s"], "worker-limit" => 0], "worker count"];
    }
}
