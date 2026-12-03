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
 *
 * @internal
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

    /**
     * Reads the id of a job without decoding the rest, so that a failure can be reported even when the job is
     * malformed. Returns -1 if there is no id.
     */
    public static function jobId(string $encoded) : int{
        $data = @unserialize($encoded, ["allowed_classes" => false]);
        return is_array($data) && isset($data[0]) && is_int($data[0]) ? $data[0] : -1;
    }

    /**
     * Encodes a list of queries to run on a worker in one go.
     *
     * @param list<CompiledQuery> $queries
     */
    public static function encodeBatchJob(int $id, array $queries, bool $wrap) : string{
        return serialize([$id, $queries, $wrap]);
    }

    /**
     * Decodes a job made by {@link encodeJob()} or {@link encodeBatchJob()}. The wrap flag is false for a single query.
     *
     * @return array{int, CompiledQuery|list<CompiledQuery>, bool}
     * @throws InvalidArgumentException if the string is malformed
     */
    public static function decodeAnyJob(string $encoded) : array{
        $data = unserialize($encoded, ["allowed_classes" => [CompiledQuery::class, QueryMode::class]]);
        if(!is_array($data) || !isset($data[0], $data[1]) || !is_int($data[0])){
            throw new InvalidArgumentException("Malformed job");
        }
        if($data[1] instanceof CompiledQuery){
            return [$data[0], $data[1], false];
        }
        if(!is_array($data[1]) || !isset($data[2]) || !is_bool($data[2])){
            throw new InvalidArgumentException("Malformed job");
        }
        $queries = [];
        foreach($data[1] as $query){
            if(!$query instanceof CompiledQuery){
                throw new InvalidArgumentException("Malformed job");
            }
            $queries[] = $query;
        }
        return [$data[0], $queries, $data[2]];
    }

    /**
     * Encodes the results of a successful batch.
     *
     * @param list<QueryResult> $results
     */
    public static function encodeBatchSuccess(int $id, array $results) : string{
        return serialize([$id, $results]);
    }

    /** Encodes the result of a successful query. */
    public static function encodeSuccess(int $id, QueryResult $result) : string{
        return serialize([$id, $result]);
    }

    /** Encodes a failure: the message of the error, the SQL that failed and its classification. */
    public static function encodeFailure(
        int $id,
        string $message,
        string $sql,
        int|string|null $errorCode = null,
        bool $transient = false,
        bool $outcomeUnknown = false
    ) : string{
        return serialize([$id, $message, $sql, $errorCode, $transient, $outcomeUnknown]);
    }

    /**
     * Decodes the result of {@link encodeSuccess()} or {@link encodeFailure()}.
     *
     * Also decodes {@link encodeBatchSuccess()}, which yields a list of results.
     *
     * @return array{int, QueryResult|list<QueryResult>|SqlException}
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
        if(isset($data[1]) && is_array($data[1])){
            $results = [];
            foreach($data[1] as $result){
                if(!$result instanceof QueryResult){
                    throw new InvalidArgumentException("Malformed result");
                }
                $results[] = $result;
            }
            return [$data[0], $results];
        }
        if(isset($data[1], $data[2]) && is_string($data[1]) && is_string($data[2])){
            $code = $data[3] ?? null;
            return [
                $data[0],
                new SqlException(
                    $data[1],
                    $data[2],
                    null,
                    is_int($code) || is_string($code) ? $code : null,
                    ($data[4] ?? false) === true,
                    ($data[5] ?? false) === true
                )
            ];
        }
        throw new InvalidArgumentException("Malformed result");
    }
}
