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

namespace kim\present\libdb\driver;

use Closure;

/**
 * A least-recently-used cache of prepared statements, keyed by SQL string.
 * Statements that fall out of the cache are passed to the disposer, which should close them.
 *
 * @template T of object
 *
 * @internal
 */
final class StatementCache{
    /** Statements of these kinds change the schema or the transaction state, so they are never cached. */
    private const array UNCACHED_PREFIXES = ["BEGIN", "COMMIT", "ROLLBACK", "CREATE", "ALTER", "DROP", "SAVEPOINT", "RELEASE"];

    /** @var array<string, T> sql => statement, the least recently used first */
    private array $statements = [];

    /**
     * @param Closure(T) : void $disposer closes an evicted statement
     */
    public function __construct(private readonly Closure $disposer, private readonly int $capacity = 128){
        if($capacity < 1){
            throw new \InvalidArgumentException("The capacity must be at least 1");
        }
    }

    /** Whether statements of this SQL may be cached. */
    public static function isCacheable(string $sql) : bool{
        //only the first word matters, so do not upper-case the whole (possibly huge) statement
        $head = strtoupper(substr(ltrim($sql), 0, 10));
        foreach(self::UNCACHED_PREFIXES as $prefix){
            if(str_starts_with($head, $prefix)){
                return false;
            }
        }
        return true;
    }

    /**
     * Returns the cached statement and marks it as the most recently used.
     *
     * @return T|null
     */
    public function get(string $sql) : ?object{
        if(!isset($this->statements[$sql])){
            return null;
        }
        $statement = $this->statements[$sql];
        unset($this->statements[$sql]);
        $this->statements[$sql] = $statement;
        return $statement;
    }

    /**
     * Stores a statement, evicting the least recently used one when the cache is full.
     *
     * @param T $statement
     */
    public function put(string $sql, object $statement) : void{
        if(isset($this->statements[$sql])){
            if($this->statements[$sql] !== $statement){
                ($this->disposer)($this->statements[$sql]);
            }
            unset($this->statements[$sql]);
        }
        $this->statements[$sql] = $statement;
        while(count($this->statements) > $this->capacity){
            $oldest = array_key_first($this->statements);
            ($this->disposer)($this->statements[$oldest]);
            unset($this->statements[$oldest]);
        }
    }

    /** Removes every statement, passing each to the disposer. */
    public function clear() : void{
        $statements = $this->statements;
        $this->statements = [];
        foreach($statements as $statement){
            ($this->disposer)($statement);
        }
    }

    public function size() : int{
        return count($this->statements);
    }
}
