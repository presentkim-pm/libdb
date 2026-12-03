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
 * Makes the queries of an entity class wait while its table is being created or altered. `createTable()` and
 * `addMissingColumns()` are the operations that open it ({@link run()}); finders and writes of the class wait for it
 * with {@link await()}, so an application does not need a "tables are ready" step before it uses its entities.
 *
 * The waiters of one round (from the first operation that started to the last one that ended) all get the first
 * failure of the round. Operations that start after the round ended are not affected by it.
 *
 * @internal
 */
final class SchemaBarrier{
    private int $active = 0;
    private ?Throwable $failure = null;
    /** @var list<array{Closure(mixed) : void, Closure(Throwable) : void}> */
    private array $waiters = [];

    /**
     * @param (Closure(Throwable) : void)|null $onLost receives what a resumed waiter throws
     */
    public function __construct(private readonly ?Closure $onLost = null){}

    /** Whether a schema operation is in flight. */
    public function isBusy() : bool{
        return $this->active > 0;
    }

    /**
     * Runs a schema operation as a barrier. The barrier is up from the moment the generator starts until it ends.
     *
     * @template T
     *
     * @param Generator<mixed, mixed, mixed, T> $operation
     *
     * @return Generator<mixed, mixed, mixed, T>
     * @throws Throwable what the operation throws
     */
    public function run(Generator $operation) : Generator{
        $this->active++;
        try{
            return yield from $operation;
        }catch(Throwable $e){
            $this->failure ??= $e;
            throw $e;
        }finally{
            $this->active--;
            if($this->active === 0){
                $this->open();
            }
        }
    }

    /**
     * Waits until no schema operation is in flight.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws Throwable the failure of the operation that was in flight
     */
    public function await() : Generator{
        if($this->active === 0){
            return;
        }
        yield from Await::promise(function(Closure $resolve, Closure $reject) : void{
            $this->waiters[] = [$resolve, $reject];
        });
    }

    private function open() : void{
        $failure = $this->failure;
        $waiters = $this->waiters;
        $this->failure = null;
        $this->waiters = [];
        foreach($waiters as [$resolve, $reject]){
            try{
                if($failure === null){
                    $resolve(null);
                }else{
                    $reject($failure);
                }
            }catch(Throwable $e){
                $this->onLost?->__invoke($e);
            }
        }
    }
}
