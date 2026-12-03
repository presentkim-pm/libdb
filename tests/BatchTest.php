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
use kim\present\libdb\Database;
use kim\present\libdb\driver\StatementCache;
use kim\present\libdb\QueryMode;
use kim\present\libdb\SqlException;
use kim\present\libdb\thread\JobCodec;
use kim\present\libdb\QueryResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Batches and the prepared statement cache, in direct mode on SQLite (or MySQL, see {@link TestDatabase}). */
#[Group("mysql")]
final class BatchTest extends TestCase{
    private Database $db;

    protected function setUp() : void{
        $this->db = TestDatabase::open();
        GeneratorRunner::await($this->db->raw([
            "sqlite" => "CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)",
            "mysql" => "CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL UNIQUE) ENGINE=InnoDB"
        ])->run());
    }

    protected function tearDown() : void{
        $this->db->close();
    }

    private static function insert(string $name) : CompiledQuery{
        return new CompiledQuery("INSERT INTO t (name) VALUES (?)", [$name], QueryMode::INSERT);
    }

    private function rowCount() : int{
        $row = GeneratorRunner::await($this->db->raw("SELECT COUNT(*) AS c FROM t")->fetchOne());
        return is_array($row) && is_int($row["c"]) ? $row["c"] : -1;
    }

    public function testBatchCommitsAll() : void{
        $results = GeneratorRunner::await($this->db->runBatch([self::insert("a"), self::insert("b")]));
        self::assertIsArray($results);
        self::assertCount(2, $results);
        self::assertInstanceOf(QueryResult::class, $results[0]);
        self::assertInstanceOf(QueryResult::class, $results[1]);
        self::assertSame(1, $results[0]->insertId);
        self::assertSame(2, $results[1]->insertId);
        self::assertSame(2, $this->rowCount());
    }

    public function testEmptyBatch() : void{
        self::assertSame([], GeneratorRunner::await($this->db->runBatch([])));
    }

    public function testBatchRollsBackAllOnFailure() : void{
        try{
            GeneratorRunner::await($this->db->runBatch([self::insert("a"), self::insert("a"), self::insert("b")]));
            self::fail("Expected an exception");
        }catch(SqlException $e){
            self::assertSame("INSERT INTO t (name) VALUES (?)", $e->getSql());
        }
        self::assertSame(0, $this->rowCount());
        //the connection is usable and not stuck in a transaction
        GeneratorRunner::await($this->db->runBatch([self::insert("a")]));
        self::assertSame(1, $this->rowCount());
    }

    public function testBatchInsideTransaction() : void{
        GeneratorRunner::await($this->db->transaction(function($tx) : \Generator{
            yield from $tx->runBatch([self::insert("a"), self::insert("b")]);
            try{
                yield from $tx->runBatch([self::insert("c"), self::insert("a")]);
                self::fail("Expected an exception");
            }catch(SqlException){
                //only the failed batch is undone, the transaction goes on
            }
            yield from $tx->runBatch([self::insert("d")]);
        }));
        self::assertSame(3, $this->rowCount());

        try{
            GeneratorRunner::await($this->db->transaction(function($tx) : \Generator{
                yield from $tx->runBatch([self::insert("x")]);
                throw new \RuntimeException("abort");
            }));
        }catch(\RuntimeException){
        }
        self::assertSame(3, $this->rowCount());
    }

    public function testStatementCacheReuseWithDifferentParams() : void{
        $select = fn(string $name) => GeneratorRunner::await(
            $this->db->raw("SELECT id FROM t WHERE name = ?", [$name])->fetchAll()
        );
        GeneratorRunner::await($this->db->runBatch([self::insert("a"), self::insert("b")]));
        self::assertSame([["id" => 1]], $select("a"));
        self::assertSame([["id" => 2]], $select("b"));
        self::assertSame([], $select("zzz"));
        self::assertSame([["id" => 1]], $select("a"));
        //a failing run does not poison the cached statement
        try{
            GeneratorRunner::await($this->db->runBatch([self::insert("a")]));
        }catch(SqlException){
        }
        GeneratorRunner::await($this->db->runBatch([self::insert("c")]));
        self::assertSame(3, $this->rowCount());
    }

    public function testSchemaChangeAfterCachedStatement() : void{
        self::assertSame(0, $this->rowCount());
        GeneratorRunner::await($this->db->raw("ALTER TABLE t ADD COLUMN extra TEXT")->run());
        self::assertSame(0, $this->rowCount());
        GeneratorRunner::await($this->db->raw("INSERT INTO t (name, extra) VALUES (?, ?)", ["a", "x"])->run());
        self::assertSame(1, $this->rowCount());
    }

    public function testCacheEvictsLeastRecentlyUsed() : void{
        $closed = [];
        /** @var StatementCache<\stdClass> $cache */
        $cache = new StatementCache(function(\stdClass $s) use (&$closed) : void{
            $closed[] = $s;
        }, 2);
        [$a, $b, $c] = [new \stdClass(), new \stdClass(), new \stdClass()];
        $cache->put("a", $a);
        $cache->put("b", $b);
        self::assertSame($a, $cache->get("a"));
        $cache->put("c", $c);
        self::assertSame([$b], $closed);
        self::assertNull($cache->get("b"));
        $cache->clear();
        self::assertSame(0, $cache->size());
        self::assertCount(3, $closed);
        self::assertFalse(StatementCache::isCacheable("  begin immediate"));
        self::assertFalse(StatementCache::isCacheable("DROP TABLE x"));
        self::assertTrue(StatementCache::isCacheable("SELECT 1"));
    }

    public function testBatchCodecRoundTrip() : void{
        $queries = [self::insert("a"), new CompiledQuery("SELECT 1", [], QueryMode::SELECT)];
        [$id, $decoded, $wrap] = JobCodec::decodeAnyJob(JobCodec::encodeBatchJob(3, $queries, true));
        self::assertSame(3, $id);
        self::assertEquals($queries, $decoded);
        self::assertTrue($wrap);

        [$id, $single, $wrap] = JobCodec::decodeAnyJob(JobCodec::encodeJob(4, $queries[0]));
        self::assertSame(4, $id);
        self::assertEquals($queries[0], $single);
        self::assertFalse($wrap);

        $results = [new QueryResult([], 1, 5), new QueryResult([["a" => 1]])];
        self::assertEquals([9, $results], JobCodec::decodeResult(JobCodec::encodeBatchSuccess(9, $results)));
    }
}
