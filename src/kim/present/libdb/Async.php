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

namespace kim\present\libdb;

use Closure;
use Generator;
use LogicException;
use SOFe\AwaitGenerator\Await;
use Throwable;

/**
 * Runs a libdb generator with callbacks, for code that does not use await-generator. Create it with
 * {@link Database::async()}:
 *
 * ```php
 * $db->async($db->raw("SELECT name FROM users")->fetchAll())->then(
 *     function(array $rows) : void{ ... },
 *     function(\Throwable $e) : void{ ... }
 * );
 * ```
 *
 * The callbacks are typed: PHPStan knows that `$rows` is what the query returns.
 *
 * @template T
 */
final class Async{
    private bool $started = false;

    /**
     * @param Generator<mixed, mixed, mixed, T>  $generator
     * @param (Closure(Throwable) : void)|null   $unhandled receives the failure when {@link then()} has no error
     *                                                      callback
     */
    public function __construct(
        private readonly Generator $generator,
        private readonly ?Closure $unhandled = null
    ){}

    /**
     * Starts the generator. When it finishes, calls the success callback with its result, or the error callback
     * with the exception it threw. Exceptions thrown by the callbacks themselves are not caught.
     *
     * Without an error callback a failure is not thrown (nobody could catch it): it is logged and given to the
     * handlers of {@link Database::onError()}.
     *
     * @param Closure(T) : void                $onSuccess
     * @param (Closure(Throwable) : void)|null $onError
     *
     * @throws LogicException if it was started already
     */
    public function then(Closure $onSuccess, ?Closure $onError = null) : void{
        if($this->started){
            throw new LogicException("This Async was started already, create another one with Database::async()");
        }
        $this->started = true;
        $generator = $this->generator;
        $unhandled = $this->unhandled;
        Await::f2c(static function() use ($generator, $onSuccess, $onError, $unhandled) : Generator{
            try{
                $value = yield from $generator;
            }catch(Throwable $e){
                if($onError !== null){
                    $onError($e);
                }elseif($unhandled !== null){
                    $unhandled($e);
                }else{
                    throw $e;
                }
                return;
            }
            $onSuccess($value);
        });
    }
}
