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
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;
use kim\present\libdb\thread\JobCodec;
use PHPUnit\Framework\TestCase;

final class JobCodecTest extends TestCase{
    public function testJobRoundTrip() : void{
        $query = new CompiledQuery("SELECT ?", [1, 1.5, "a", null], QueryMode::SELECT);
        [$id, $decoded] = JobCodec::decodeJob(JobCodec::encodeJob(7, $query));
        self::assertSame(7, $id);
        self::assertEquals($query, $decoded);
    }

    public function testResultRoundTrip() : void{
        $result = new QueryResult([["a" => 1, "b" => null]], 2, 3);
        self::assertEquals([4, $result], JobCodec::decodeResult(JobCodec::encodeSuccess(4, $result)));
    }

    public function testFailureKeepsMessageAndSql() : void{
        [$id, $error] = JobCodec::decodeResult(JobCodec::encodeFailure(5, "boom", "SELECT 1"));
        self::assertSame(5, $id);
        self::assertInstanceOf(SqlException::class, $error);
        self::assertSame("boom", $error->getMessage());
        self::assertSame("SELECT 1", $error->getSql());
    }

    public function testMalformedInputIsRejected() : void{
        $this->expectException(InvalidArgumentException::class);
        JobCodec::decodeResult(serialize("nope"));
    }
}
