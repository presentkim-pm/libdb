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

/**
 * The changes of one entity that were taken for one UPDATE, with what is needed to undo or confirm them.
 *
 * @internal
 */
final readonly class TakenChanges{
    /**
     * @param array<string, mixed> $sent     property name => the value that is written (counters: the new total)
     * @param array<string, mixed> $previous property name => what the database held before: the value, or for
     *                                       array properties its JSON
     * @param int                  $take     the write number of the take, see {@link EntityState::takeChanges()}
     * @param int|null             $version  the version the UPDATE expects the row to have, null without #[Version]
     */
    public function __construct(
        public array $sent,
        public array $previous,
        public int $take,
        public ?int $version
    ){}

    /** Whether there is nothing to write. */
    public function isEmpty() : bool{
        return $this->sent === [];
    }

    /**
     * The values to bind: the new value, or for a counter the difference to what the database held.
     *
     * @return array<string, mixed>
     */
    public function bound(EntityMetadata $meta) : array{
        $bound = $this->sent;
        if($meta->hasCounters){
            foreach($bound as $name => $value){
                if($meta->properties[$name]->counter){
                    $bound[$name] = self::delta($value, $this->previous[$name] ?? 0);
                }
            }
        }
        return $bound;
    }

    /** The difference of two numbers of a counter. */
    public static function delta(mixed $new, mixed $old) : int|float{
        $new = is_int($new) || is_float($new) ? $new : 0;
        $old = is_int($old) || is_float($old) ? $old : 0;
        return $new - $old;
    }
}
