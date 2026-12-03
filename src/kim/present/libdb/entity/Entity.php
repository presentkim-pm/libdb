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

use LogicException;

/**
 * Base class of the objects stored in a table. Declare the columns as public typed properties and describe them with
 * the attributes of `kim\present\libdb\entity\attribute`, then use the class through an {@link EntityRepository}.
 *
 * A new entity is a plain object. Once the repository stores it (or loads it), libdb takes over its persisted
 * properties: reading them and assigning to them works as before, but every change is noted and saved by the next
 * flush. Property names are the only API of an entity, so give your own methods any name you like. libdb keeps its
 * bookkeeping outside of the object and adds no public method but the property magic and {@link __clone()}.
 *
 * The magic methods are how that works, and you never call them yourself (so the API reference does not list them
 * one by one; they are tagged `@internal`). Once an entity is managed, libdb removes the persisted properties from the
 * object, so PHP routes every access through them:
 * - `__get()` is `$entity->name`: it returns the stored value (arrays by reference, so `$entity->tags[] = "x"` works);
 * - `__set()` is `$entity->name = $value`: it checks the type, notes the change for the next flush and throws a
 *   `LogicException` for the id, for a property that is not persisted, and for a detached entity;
 * - `__isset()` is `isset($entity->name)`: true for a persisted property of a managed entity whose value is not null,
 *   like `isset()` on a plain property;
 * - `__unset()` is `unset($entity->name)`: always a `LogicException`, a persisted property cannot be removed;
 * - `__clone()` (a public, final method) throws a `LogicException` for a managed entity: two objects cannot share a row.
 *   Create a new entity and persist it instead.
 * A property that is `#[Transient]` is an ordinary PHP property and never goes through these methods.
 *
 * The constructor of your class does not run when an entity is loaded from the database. Put the setup of
 * transient fields into {@link onLoad()} instead.
 */
abstract class Entity{
    /** Set by libdb once the entity is managed, so that a clone of a managed entity is noticed. */
    private bool $libdbManaged = false;

    /**
     * Returns a persisted property. Arrays are returned by reference, so that `$entity->tags[] = "x"` changes the
     * stored array. Every other value is returned as a copy: a reference taken to it does not reach the entity.
     * PHP calls this for `$entity->name`; you do not call it yourself, see the class description.
     *
     * @internal
     * @throws LogicException if the property is not a persisted property of this entity
     */
    public function &__get(string $name) : mixed{
        $state = EntityLink::state($this) ?? throw new LogicException(
            "Undefined or inaccessible property " . static::class . "::$" . $name
        );
        return $state->read($this, $name);
    }

    /**
     * Assigns a persisted property and notes the change for the next flush. PHP calls this for
     * `$entity->name = $value`; you do not call it yourself, see the class description.
     *
     * @internal
     * @throws LogicException if the property is not persisted, is the id, or the entity is detached
     * @throws \InvalidArgumentException if the value does not fit the property type
     */
    public function __set(string $name, mixed $value) : void{
        $state = EntityLink::state($this) ?? throw new LogicException(
            "Undefined or inaccessible property " . static::class . "::$" . $name
        );
        $state->write($this, $name, $value);
    }

    /**
     * Returns whether the property is a persisted property of a managed entity. PHP calls this for
     * `isset($entity->name)`; you do not call it yourself, see the class description.
     *
     * @internal
     */
    public function __isset(string $name) : bool{
        return EntityLink::state($this)?->has($name) ?? false;
    }

    /**
     * PHP calls this for `unset($entity->name)`; you do not call it yourself, see the class description.
     *
     * @internal
     * @throws LogicException always: persisted properties cannot be removed
     */
    public function __unset(string $name) : void{
        throw new LogicException("Property " . static::class . "::$" . $name . " cannot be unset");
    }

    /** @throws LogicException if the entity is managed, because two objects cannot share one row */
    final public function __clone() : void{
        if($this->libdbManaged){
            throw new LogicException(
                "A stored " . static::class . " cannot be cloned: create a new one and persist it"
            );
        }
    }

    /**
     * Called after libdb loaded the entity from the database, and after {@link EntityRepository::refresh()}
     * reloaded it. The constructor does not run for loaded entities, so use this hook to prepare fields that are not
     * persisted (properties marked `#[Transient]`, caches, objects built from the persisted values). It does not run
     * for entities that you created yourself.
     */
    protected function onLoad() : void{
    }
}
