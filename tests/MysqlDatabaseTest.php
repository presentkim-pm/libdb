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
use kim\present\libdb\SqlException;
use kim\present\libdb\Transaction;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Runs against a real MySQL server, configured by the LIBDB_MYSQL_* environment variables. */
#[Group("mysql")]
final class MysqlDatabaseTest extends TestCase{
    private Database $db;

    protected function setUp() : void{
        $host = getenv("LIBDB_MYSQL_HOST");
        if($host === false || $host === ""){
            self::markTestSkipped("LIBDB_MYSQL_HOST is not set");
        }
        if(!extension_loaded("mysqli")){
            self::markTestSkipped("ext-mysqli is not available");
        }
        $this->db = Database::createDirect(DatabaseConfig::mysql(
            host: $host,
            username: self::env("LIBDB_MYSQL_USER", "root"),
            password: self::env("LIBDB_MYSQL_PASSWORD", ""),
            schema: self::env("LIBDB_MYSQL_SCHEMA", "libdb_test")
        ));
        GeneratorRunner::await($this->db->raw("DROP TABLE IF EXISTS libdb_t")->run());
        GeneratorRunner::await($this->db->raw("DROP TABLE IF EXISTS libdb_migrations")->run());
        GeneratorRunner::await($this->db->raw(
            "CREATE TABLE libdb_t (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(32) NOT NULL, score DOUBLE NULL) ENGINE=InnoDB"
        )->run());
    }

    protected function tearDown() : void{
        if(isset($this->db)){
            $this->db->close();
        }
    }

    public function testRawCrudAndTypes() : void{
        self::assertSame(1, GeneratorRunner::await(
            $this->db->raw("INSERT INTO libdb_t (name, score) VALUES (:n, :s)", ["n" => "a", "s" => 1.5])->insertId()
        ));
        GeneratorRunner::await($this->db->raw("INSERT INTO libdb_t (name) VALUES (?)", ["b"])->insertId());
        self::assertSame(
            [["id" => 1, "name" => "a", "score" => 1.5], ["id" => 2, "name" => "b", "score" => null]],
            GeneratorRunner::await($this->db->raw("SELECT * FROM libdb_t ORDER BY id")->fetchAll())
        );
        self::assertSame(2, GeneratorRunner::await($this->db->raw("UPDATE libdb_t SET name = UPPER(name)")->execute()));
    }

    public function testInitCommandsRunOnTheConnection() : void{
        $db = Database::createDirect(DatabaseConfig::mysql(
            host: self::env("LIBDB_MYSQL_HOST", "127.0.0.1"),
            username: self::env("LIBDB_MYSQL_USER", "root"),
            password: self::env("LIBDB_MYSQL_PASSWORD", ""),
            schema: self::env("LIBDB_MYSQL_SCHEMA", "libdb_test"),
            initCommands: ["SET @libdb_init = 7", "SET SESSION time_zone = '+00:00'"]
        ));
        try{
            self::assertEquals(7, GeneratorRunner::await($db->raw("SELECT @libdb_init")->fetchValue()));
            self::assertSame("+00:00", GeneratorRunner::await($db->raw("SELECT @@session.time_zone")->fetchValue()));
        }finally{
            $db->close();
        }
    }

    public function testReadTimeoutEndsAStatementThatTakesTooLong() : void{
        $db = Database::createDirect(DatabaseConfig::mysql(
            host: self::env("LIBDB_MYSQL_HOST", "127.0.0.1"),
            username: self::env("LIBDB_MYSQL_USER", "root"),
            password: self::env("LIBDB_MYSQL_PASSWORD", ""),
            schema: self::env("LIBDB_MYSQL_SCHEMA", "libdb_test"),
            readTimeout: 1
        ));
        try{
            $started = microtime(true);
            try{
                GeneratorRunner::await($db->raw("SELECT SLEEP(4)")->fetchAll());
                self::fail("expected the read timeout to end the statement");
            }catch(SqlException $e){
                // the client reports a timed-out read as 2013 or 2006 depending on the libmysqlclient/mysqlnd version
                // mysqlnd reports the timeout as 2006; the driver must treat it like 2013 and not run it again
                self::assertSame(2013, $e->getErrorCode());
                self::assertLessThan(1.8, microtime(true) - $started, "a timed-out statement must not be retried");
            }
            // the connection is replaced and works again
            self::assertEquals(1, GeneratorRunner::await($db->raw("SELECT 1")->fetchValue()));
        }finally{
            $db->close();
        }
    }

    public function testAWriteOnAKilledConnectionIsNotRunAgain() : void{
        $this->killTheConnection();
        try{
            GeneratorRunner::await($this->db->raw("INSERT INTO libdb_t (name) VALUES ('once')")->insertId());
            self::fail("expected the write on a dead connection to fail");
        }catch(SqlException $e){
            // 2006 (or 2013 on some clients): either way libdb cannot know that the statement was not sent
            self::assertTrue($e->isOutcomeUnknown());
            self::assertFalse($e->isTransient());
        }
        // the connection is replaced, and the failed statement was not run on the new one
        self::assertEquals(
            0,
            GeneratorRunner::await($this->db->raw("SELECT COUNT(*) FROM libdb_t WHERE name = 'once'")->fetchValue())
        );
    }

    public function testASelectOnAKilledConnectionIsRunAgain() : void{
        $this->killTheConnection();
        try{
            self::assertEquals(1, GeneratorRunner::await($this->db->raw("SELECT 1")->fetchValue()));
        }catch(SqlException $e){
            // 2013 ("lost connection") is not a "never sent" code, so the client of this server is not retried
            self::assertSame(2013, $e->getErrorCode());
            self::assertFalse($e->isOutcomeUnknown());
        }
    }

    /** Ends the connection of the database from the server side, as a restart or `wait_timeout` would. */
    private function killTheConnection() : void{
        $id = GeneratorRunner::await($this->db->raw("SELECT CONNECTION_ID()")->fetchValue());
        self::assertIsNumeric($id);
        $other = new \mysqli(
            self::env("LIBDB_MYSQL_HOST", "127.0.0.1"),
            self::env("LIBDB_MYSQL_USER", "root"),
            self::env("LIBDB_MYSQL_PASSWORD", ""),
            self::env("LIBDB_MYSQL_SCHEMA", "libdb_test")
        );
        try{
            $other->query("KILL " . (int) $id);
        }finally{
            $other->close();
        }
        // the server closes the killed connection a moment later
        usleep(200_000);
    }

    public function testUniqueViolationIsRecognized() : void{
        GeneratorRunner::await($this->db->raw("CREATE UNIQUE INDEX libdb_t_name ON libdb_t (name)")->run());
        GeneratorRunner::await($this->db->raw("INSERT INTO libdb_t (name) VALUES ('a')")->run());
        try{
            GeneratorRunner::await($this->db->raw("INSERT INTO libdb_t (name) VALUES ('a')")->run());
            self::fail("expected a duplicate");
        }catch(SqlException $e){
            self::assertTrue($e->isUniqueViolation());
            self::assertSame(1062, $e->getErrorCode());
        }
    }

    public function testFailureCarriesTheSql() : void{
        try{
            GeneratorRunner::await($this->db->raw("SELECT * FROM libdb_missing")->fetchAll());
            self::fail("Expected an exception");
        }catch(SqlException $e){
            self::assertSame("SELECT * FROM libdb_missing", $e->getSql());
        }
    }

    public function testTransactionCommitAndRollback() : void{
        GeneratorRunner::await($this->db->transaction(
            function(Transaction $tx) : \Generator{
            return yield from $tx->raw("INSERT INTO libdb_t (name) VALUES ('kept')")->execute();
        }
        ));
        try{
            GeneratorRunner::await($this->db->transaction(function(Transaction $tx) : \Generator{
                yield from $tx->raw("INSERT INTO libdb_t (name) VALUES ('lost')")->execute();
                throw new RuntimeException("body failed");
            }));
            self::fail("Expected an exception");
        }catch(RuntimeException){
        }
        $rows = GeneratorRunner::await($this->db->raw("SELECT name FROM libdb_t")->fetchAll());
        self::assertSame([["name" => "kept"]], $rows);
    }

    public function testMigrateTwiceAppliesOnce() : void{
        $calls = 0;
        $steps = [1 => function(Transaction $tx) use (&$calls) : \Generator{
            ++$calls;
            yield from $tx->raw("INSERT INTO libdb_t (name) VALUES ('seed')")->execute();
        }];
        self::assertSame(1, GeneratorRunner::await($this->db->migrate("mysql-test", $steps)));
        self::assertSame(1, GeneratorRunner::await($this->db->migrate("mysql-test", $steps)));
        self::assertSame(1, $calls);
    }

    private static function env(string $name, string $default) : string{
        $value = getenv($name);
        return $value === false ? $default : $value;
    }
}
