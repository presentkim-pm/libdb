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

use Generator;
use PHPUnit\Framework\Assert;
use SOFe\AwaitGenerator\Await;
use Throwable;

/** Drives await-generator coroutines that finish synchronously, as they do on a direct database. */
final class GeneratorRunner{
    private function __construct(){}

    /**
     * Runs the generator to its end and returns its result, or throws what it threw.
     *
     * @param Generator<mixed, mixed, mixed, mixed> $generator
     */
    public static function await(Generator $generator) : mixed{
        [$done, $result, $error] = self::start($generator);
        if(!$done()){
            Assert::fail("The generator did not finish synchronously");
        }
        $thrown = $error();
        if($thrown !== null){
            throw $thrown;
        }
        return $result();
    }

    /**
     * Starts the generator and returns accessors for its state, for coroutines that are resumed later.
     *
     * @param Generator<mixed, mixed, mixed, mixed> $generator
     *
     * @return array{\Closure() : bool, \Closure() : mixed, \Closure() : ?Throwable} finished, result, error
     */
    public static function start(Generator $generator) : array{
        $done = false;
        $result = null;
        $error = null;
        Await::g2c((function() use ($generator, &$done, &$result, &$error) : Generator{
            try{
                $result = yield from $generator;
            }catch(Throwable $e){
                $error = $e;
            }
            $done = true;
        })());
        return [
            function() use (&$done) : bool{
                return $done;
            },
            function() use (&$result) : mixed{
                return $result;
            },
            function() use (&$error) : ?Throwable{
                return $error;
            }
        ];
    }
}
