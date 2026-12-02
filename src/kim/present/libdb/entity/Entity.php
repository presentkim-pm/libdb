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
 * flush. Property names are the only API of an entity, so give your own methods any name you like.
 */
abstract class Entity{
    private ?EntityState $libdbState = null;

    /**
     * @throws LogicException if the property is not a persisted property of this entity
     */
    public function &__get(string $name) : mixed{
        $state = $this->libdbState ?? throw new LogicException(
            "Undefined or inaccessible property " . static::class . "::$" . $name
        );
        return $state->read($this, $name);
    }

    /**
     * @throws LogicException if the property is not persisted, is the id, or the entity is detached
     * @throws \InvalidArgumentException if the value does not fit the property type
     */
    public function __set(string $name, mixed $value) : void{
        $state = $this->libdbState ?? throw new LogicException(
            "Undefined or inaccessible property " . static::class . "::$" . $name
        );
        $state->write($this, $name, $value);
    }

    public function __isset(string $name) : bool{
        return $this->libdbState?->has($name) ?? false;
    }

    /** @throws LogicException always: persisted properties cannot be removed */
    public function __unset(string $name) : void{
        throw new LogicException("Property " . static::class . "::$" . $name . " cannot be unset");
    }

    /** @throws LogicException if the entity is managed, because two objects cannot share one row */
    final public function __clone() : void{
        if($this->libdbState !== null){
            throw new LogicException(
                "A stored " . static::class . " cannot be cloned: create a new one and persist it"
            );
        }
    }

    /** @internal used by libdb */
    final public function libdbState() : ?EntityState{
        return $this->libdbState;
    }

    /** @internal used by libdb */
    final public function libdbAttach(?EntityState $state) : void{
        $this->libdbState = $state;
    }
}
