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

namespace kim\present\libdb\entity;

use Closure;
use Generator;
use SOFe\AwaitGenerator\Await;
use Throwable;

/**
 * An operation that starts when it is created, not when somebody awaits it. The entity write methods use it, so that
 * forgetting `yield from` still performs the write: the caller only waits for the result.
 *
 * @internal
 */
final class EagerOperation{
    private bool $done = false;
    private mixed $result = null;
    private ?Throwable $error = null;
    private bool $awaited = false;
    /** @var (Closure(mixed) : void)|null */
    private ?Closure $resolve = null;
    /** @var (Closure(Throwable) : void)|null */
    private ?Closure $reject = null;

    /**
     * @param Generator<mixed, mixed, mixed, mixed> $operation
     * @param (Closure(Throwable) : void)|null $onLost called with a failure that nobody was waiting for
     */
    public function __construct(Generator $operation, private readonly ?Closure $onLost){
        Await::g2c($operation, function(mixed $result) : void{
            $this->finish($result, null);
        }, function(Throwable $error) : void{
            $this->finish(null, $error);
        });
    }

    /**
     * Waits for the result of the operation, or throws what it threw.
     *
     * @return Generator<mixed, mixed, mixed, mixed>
     * @throws Throwable
     */
    public function wait() : Generator{
        $this->awaited = true;
        if(!$this->done){
            yield from Await::promise(function(Closure $resolve, Closure $reject) : void{
                $this->resolve = $resolve;
                $this->reject = $reject;
            });
        }
        if($this->error !== null){
            throw $this->error;
        }
        return $this->result;
    }

    private function finish(mixed $result, ?Throwable $error) : void{
        $this->done = true;
        $this->result = $result;
        $this->error = $error;
        if($this->resolve !== null && $this->reject !== null){
            // the waiter is resumed here: whatever its code throws is its own business, not the operation's
            $resolve = $this->resolve;
            $reject = $this->reject;
            $this->resolve = null;
            $this->reject = null;
            try{
                if($error === null){
                    $resolve($result);
                }else{
                    $reject($error);
                }
            }catch(Throwable $lost){
                $this->onLost?->__invoke($lost);
            }
            return;
        }
        if($error !== null && !$this->awaited){
            $this->onLost?->__invoke($error);
        }
    }
}
