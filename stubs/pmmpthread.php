<?php

/*
 * Declarations of the pmmpthread classes that libdb uses, for PHPStan only (never loaded at runtime).
 * The extension is not installed on the machines that analyse this library, and PHPStan stub files only
 * refine classes that already exist, so the classes are declared here.
 */

declare(strict_types=1);

namespace pmmp\thread;

/**
 * @implements \IteratorAggregate<array-key, mixed>
 */
abstract class ThreadSafe implements \IteratorAggregate{
    /**
     * @template TReturn
     * @param \Closure() : TReturn $function
     * @param mixed ...$args
     * @return TReturn
     */
    public function synchronized(\Closure $function, mixed ...$args) : mixed{}

    /** @param int $timeout microseconds, 0 waits forever */
    public function wait(int $timeout = 0) : bool{}

    public function notify() : bool{}

    public function notifyOne() : bool{}

    public function getIterator() : \Iterator{}
}

/**
 * @template TKey of array-key
 * @template TValue
 * @implements \ArrayAccess<TKey, TValue>
 */
final class ThreadSafeArray extends ThreadSafe implements \Countable, \ArrayAccess{
    /** @return TValue|null */
    public function pop() : mixed{}

    /** @return TValue|null */
    public function shift() : mixed{}

    public function count() : int{}

    /** @param TKey|null $offset */
    public function offsetExists(mixed $offset) : bool{}

    /**
     * @param TKey $offset
     * @return TValue
     */
    public function offsetGet(mixed $offset) : mixed{}

    /**
     * @param TKey|null $offset
     * @param TValue $value
     */
    public function offsetSet(mixed $offset, mixed $value) : void{}

    /** @param TKey $offset */
    public function offsetUnset(mixed $offset) : void{}
}

abstract class Runnable extends ThreadSafe{
    abstract public function run() : void;

    public function isRunning() : bool{}

    public function isTerminated() : bool{}
}

abstract class Thread extends Runnable{
    public const INHERIT_NONE = 0;
    public const INHERIT_ALL = 0x1118;

    public function start(int $options = Thread::INHERIT_ALL) : bool{}

    public function join() : bool{}

    public function isStarted() : bool{}

    public function isJoined() : bool{}

    public function getThreadId() : int{}
}
