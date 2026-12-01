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

namespace kim\present\libdb\thread;

use InvalidArgumentException;
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\SqlException;

/**
 * Turns jobs and their results into the strings that travel through thread-safe arrays,
 * because only scalars and thread-safe objects can be stored there.
 */
final class JobCodec{
    private function __construct(){}

    /** Encodes a query to run on a worker. */
    public static function encodeJob(int $id, CompiledQuery $query) : string{
        return serialize([$id, $query]);
    }

    /**
     * Decodes the result of {@link encodeJob()}.
     *
     * @return array{int, CompiledQuery}
     * @throws InvalidArgumentException if the string is malformed
     */
    public static function decodeJob(string $encoded) : array{
        $data = unserialize($encoded, ["allowed_classes" => [CompiledQuery::class, QueryMode::class]]);
        if(!is_array($data) || !isset($data[0], $data[1]) || !is_int($data[0]) || !$data[1] instanceof CompiledQuery){
            throw new InvalidArgumentException("Malformed job");
        }
        return [$data[0], $data[1]];
    }

    /** Encodes the result of a successful query. */
    public static function encodeSuccess(int $id, QueryResult $result) : string{
        return serialize([$id, $result]);
    }

    /** Encodes a failure: the message of the error and the SQL that failed. */
    public static function encodeFailure(int $id, string $message, string $sql) : string{
        return serialize([$id, $message, $sql]);
    }

    /**
     * Decodes the result of {@link encodeSuccess()} or {@link encodeFailure()}.
     *
     * @return array{int, QueryResult|SqlException}
     * @throws InvalidArgumentException if the string is malformed
     */
    public static function decodeResult(string $encoded) : array{
        $data = unserialize($encoded, ["allowed_classes" => [QueryResult::class]]);
        if(!is_array($data) || !isset($data[0]) || !is_int($data[0])){
            throw new InvalidArgumentException("Malformed result");
        }
        if(isset($data[1]) && $data[1] instanceof QueryResult){
            return [$data[0], $data[1]];
        }
        if(isset($data[1], $data[2]) && is_string($data[1]) && is_string($data[2])){
            return [$data[0], new SqlException($data[1], $data[2])];
        }
        throw new InvalidArgumentException("Malformed result");
    }
}
