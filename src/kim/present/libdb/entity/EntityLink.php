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
use Throwable;
use WeakMap;

/**
 * Keeps what libdb knows about an entity object outside of the object, so that {@link Entity} has no public helper
 * that could clash with the properties and methods of your own class.
 *
 * @internal
 */
final class EntityLink{
    /** @var WeakMap<Entity, EntityState>|null */
    private static ?WeakMap $states = null;
    /** @var WeakMap<Entity, EntityStore>|null the store that a persisted, not yet stored entity waits in */
    private static ?WeakMap $queued = null;
    /** @var WeakMap<Entity, Throwable>|null why the INSERT of an entity was given up */
    private static ?WeakMap $failures = null;
    /** @var (Closure(Entity) : void)|null */
    private static ?Closure $loadHook = null;
    /** @var (Closure(Entity) : void)|null */
    private static ?Closure $markHook = null;

    private function __construct(){}

    public static function state(Entity $entity) : ?EntityState{
        return (self::$states ??= new WeakMap())[$entity] ?? null;
    }

    public static function attach(Entity $entity, EntityState $state) : void{
        $states = self::$states ??= new WeakMap();
        $states[$entity] = $state;
        self::$markHook ??= Closure::bind(
            static function(Entity $entity) : void{
                $entity->libdbManaged = true;
            },
            null,
            Entity::class
        );
        (self::$markHook ?? throw new \LogicException("The mark hook could not be created"))($entity);
    }

    public static function queuedIn(Entity $entity) : ?EntityStore{
        return (self::$queued ??= new WeakMap())[$entity] ?? null;
    }

    public static function queue(Entity $entity, EntityStore $store) : void{
        $queued = self::$queued ??= new WeakMap();
        $queued[$entity] = $store;
    }

    public static function unqueue(Entity $entity) : void{
        $queued = self::$queued ??= new WeakMap();
        unset($queued[$entity]);
    }

    /** Remembers why the INSERT of the entity was given up, for the `save()` that waits for it. */
    public static function fail(Entity $entity, Throwable $error) : void{
        $failures = self::$failures ??= new WeakMap();
        $failures[$entity] = $error;
    }

    public static function failure(Entity $entity) : ?Throwable{
        return (self::$failures ??= new WeakMap())[$entity] ?? null;
    }

    public static function clearFailure(Entity $entity) : void{
        $failures = self::$failures ??= new WeakMap();
        unset($failures[$entity]);
    }

    /** Calls the protected {@link Entity::onLoad()} hook. */
    public static function load(Entity $entity) : void{
        self::$loadHook ??= Closure::bind(
            static function(Entity $entity) : void{
                $entity->onLoad();
            },
            null,
            Entity::class
        );
        (self::$loadHook ?? throw new \LogicException("The load hook could not be created"))($entity);
    }
}
