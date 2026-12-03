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
use kim\present\libdb\DatabaseClosedException;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\SqlException;
use kim\present\libdb\Telemetry;
use kim\present\libdb\thread\LogThrottle;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group("mysql")]
final class ObservabilityTest extends TestCase{
    public function testLogThrottleSilencesRepeatsAndCountsThem() : void{
        $now = 100.0;
        $throttle = new LogThrottle(static function() use (&$now) : float{
            return $now;
        }, 30.0);
        self::assertSame("down", $throttle->filter("down"));
        self::assertNull($throttle->filter("down"));
        $now += 10.0;
        self::assertNull($throttle->filter("down"));
        self::assertSame("other", $throttle->filter("other"), "another message is not affected");
        $now += 25.0;
        self::assertSame("down (repeated 2 more times in the last 35 s)", $throttle->filter("down"));
        $now += 31.0;
        self::assertSame("down", $throttle->filter("down"), "nothing was suppressed in between");
    }

    public function testLogThrottleForgetsOldMessagesInsteadOfGrowing() : void{
        $now = 0.0;
        $throttle = new LogThrottle(static function() use (&$now) : float{
            return $now;
        }, 30.0);
        for($i = 0; $i < 500; ++$i){
            self::assertSame("m" . $i, $throttle->filter("m" . $i));
            $now += 0.01;
        }
        self::assertNull($throttle->filter("m499"), "a recent message is still quiet");
    }

    public function testTelemetryReportsErrorsToHandlersAndLogsThemOnceInAWhile() : void{
        $now = 0.0;
        $warnings = [];
        $telemetry = new Telemetry(
            static function(string $message) use (&$warnings) : void{
                $warnings[] = $message;
            },
            null,
            static fn() : float => 1000.0,
            new LogThrottle(static function() use (&$now) : float{
                return $now;
            }),
        );
        $handled = [];
        $telemetry->addErrorHandler(static function($error) use (&$handled) : void{
            $handled[] = $error->getMessage();
        });
        $telemetry->addErrorHandler(static function() : void{
            throw new \RuntimeException("a broken handler does not stop the others");
        });
        $telemetry->addErrorHandler(static function($error) use (&$handled) : void{
            $handled[] = "again " . $error->getMessage();
        });
        for($i = 0; $i < 5; ++$i){
            $telemetry->reportError(new DatabaseClosedException());
        }
        self::assertCount(10, $handled, "every failure reaches every handler");
        self::assertCount(2, $warnings, "the log gets the failure once, and the broken handler once");
        $lastError = $telemetry->snapshot()[4];
        self::assertIsString($lastError);
        self::assertStringContainsString(DatabaseClosedException::class, $lastError);
        self::assertSame(1000.0, $telemetry->snapshot()[5]);
        $telemetry->reportError(new \LogicException("not a database failure"));
        self::assertCount(10, $handled, "handlers only get DatabaseExceptions");
    }

    public function testSlowQueryHandlerAndStats() : void{
        $db = TestDatabase::open();
        try{
            $before = $db->getStats();
            $slow = [];
            $db->onSlowQuery(0.0, static function(string $sql, float $ms) use (&$slow) : void{
                $slow[] = [$sql, $ms];
            });
            GeneratorRunner::await($db->raw("SELECT 1")->fetchAll());
            self::assertCount(1, $slow);
            self::assertSame("SELECT 1", $slow[0][0]);
            self::assertGreaterThanOrEqual(0.0, $slow[0][1]);

            $db->onSlowQuery(60_000.0, static function() use (&$slow) : void{
                $slow[] = ["too slow", 0.0];
            });
            GeneratorRunner::await($db->raw("SELECT 2")->fetchAll());
            self::assertCount(1, $slow, "a fast query is not reported");

            try{
                GeneratorRunner::await($db->raw("SELEC 3")->fetchAll());
                self::fail("expected a syntax error");
            }catch(SqlException){
            }
            $stats = $db->getStats();
            self::assertSame(3, $stats->queriesRun - $before->queriesRun);
            self::assertSame(1, $stats->queriesFailed - $before->queriesFailed);
            self::assertNotNull($stats->lastError);
            self::assertStringContainsString(SqlException::class, $stats->lastError);
            self::assertNotNull($stats->lastErrorAt);
            self::assertSame(0, $stats->queuedQueries);
            self::assertSame(0, $stats->inFlightQueries);
            self::assertSame([0], $stats->workerLoad);
            self::assertSame(0, $stats->dirtyEntities);
            self::assertSame(0, $stats->pendingEntities);
            self::assertSame(0, $stats->stuckEntities);
        }finally{
            $db->close();
        }
    }

    public function testASlowQueryHandlerThatThrowsDoesNotBreakTheQuery() : void{
        $db = TestDatabase::open();
        try{
            $db->onSlowQuery(0.0, static function() : void{
                throw new \RuntimeException("handler bug");
            });
            self::assertSame([["v" => 1]], GeneratorRunner::await($db->raw("SELECT 1 AS v")->fetchAll()));
        }finally{
            $db->close();
        }
    }

    public function testFlushesAreCounted() : void{
        $db = Database::createDirect(DatabaseConfig::sqlite(":memory:"));
        try{
            GeneratorRunner::await($db->flush());
            GeneratorRunner::await($db->flush());
            $stats = $db->getStats();
            self::assertSame(2, $stats->flushCount);
            self::assertGreaterThanOrEqual(0.0, $stats->averageFlushMs);
        }finally{
            $db->close();
        }
    }

    public function testSqlExceptionMessageShowsAShortSqlExcerpt() : void{
        $sql = "SELECT   *\n  FROM missing_table WHERE name = ?";
        $e = new SqlException("no such table: missing_table", $sql);
        self::assertSame("no such table: missing_table [SQL: SELECT * FROM missing_table WHERE name = ?]", $e->getMessage());
        self::assertSame("no such table: missing_table", $e->getDriverMessage());
        self::assertSame($sql, $e->getSql());

        $long = new SqlException("boom", "SELECT " . str_repeat("a, ", 100) . "b FROM t");
        self::assertLessThan(160, strlen($long->getMessage()));
        self::assertStringEndsWith("...]", $long->getMessage());

        self::assertSame("Failed to connect", (new SqlException("Failed to connect"))->getMessage());
    }

    public function testTheMessageDoesNotGrowWhenItCrossesTheThreadBoundary() : void{
        $driver = new \kim\present\libdb\driver\SqliteDriver(":memory:");
        try{
            $driver->execute(new \kim\present\libdb\CompiledQuery("SELEC 1", [], \kim\present\libdb\QueryMode::SELECT));
            self::fail("expected a syntax error");
        }catch(SqlException $e){
            self::assertSame(1, substr_count($e->getMessage(), "[SQL:"));
            $encoded = \kim\present\libdb\thread\JobCodec::encodeFailure(1, $e->getDriverMessage(), $e->getSql(), $e->getErrorCode());
            $decoded = \kim\present\libdb\thread\JobCodec::decodeResult($encoded)[1];
            self::assertInstanceOf(SqlException::class, $decoded);
            self::assertSame($e->getMessage(), $decoded->getMessage());
        }
        $driver->close();
    }

    public function testAsyncRunsAGeneratorWithCallbacks() : void{
        $db = TestDatabase::open();
        try{
            $result = null;
            $db->async($db->raw("SELECT 1 AS v")->fetchAll())->then(static function(array $rows) use (&$result) : void{
                $result = $rows;
            });
            self::assertSame([["v" => 1]], $result);

            $error = null;
            $db->async($db->raw("SELEC 1")->fetchAll())->then(
                static function() : void{
                    self::fail("the query must fail");
                },
                static function(\Throwable $e) use (&$error) : void{
                    $error = $e;
                }
            );
            self::assertInstanceOf(SqlException::class, $error);
        }finally{
            $db->close();
        }
    }

    public function testAsyncWithoutAnErrorCallbackReportsInsteadOfThrowing() : void{
        $db = TestDatabase::open();
        try{
            $async = $db->async($db->raw("SELEC 1")->fetchAll());
            $async->then(static function() : void{
                self::fail("the query must fail");
            });
            self::assertSame(1, $db->getStats()->queriesFailed);
            try{
                $async->then(static function() : void{
                });
                self::fail("an Async runs once");
            }catch(\LogicException){
            }
        }finally{
            $db->close();
        }
    }
}
