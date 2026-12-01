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

namespace kim\present\libdb\tests\dsl;

use Generator;
use SOFe\AwaitGenerator\Await;

/** Drives generators of queries that complete synchronously. */
final class Sync{
    private function __construct(){}

    /**
     * Runs the generator to its end and returns its result, or throws what it threw.
     *
     * @template T
     * @param Generator<mixed, mixed, mixed, T> $generator
     * @return T
     */
    public static function run(Generator $generator) : mixed{
        $box = null;
        $error = null;
        Await::g2c(
            $generator,
            static function(mixed $result) use (&$box) : void{
                $box = [$result];
            },
            static function(\Throwable $e) use (&$error) : void{
                $error = $e;
            }
        );
        if($error instanceof \Throwable){
            throw $error;
        }
        if($box === null){
            throw new \LogicException("The generator did not complete synchronously");
        }
        return $box[0];
    }
}
