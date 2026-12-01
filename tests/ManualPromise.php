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

use Closure;
use Generator;
use SOFe\AwaitGenerator\Await;

/** A coroutine suspension point that the test resumes by hand. */
final class ManualPromise{
    /** @var (Closure() : void)|null */
    private ?Closure $resolver = null;

    /**
     * Suspends the awaiting coroutine until {@link resolve()} is called.
     *
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    public function wait() : Generator{
        return yield from Await::promise(function(Closure $resolve) : void{
            $this->resolver = $resolve;
        });
    }

    /** Resumes the suspended coroutine. */
    public function resolve() : void{
        $resolver = $this->resolver ?? throw new \LogicException("Nobody is waiting");
        $this->resolver = null;
        $resolver();
    }
}
