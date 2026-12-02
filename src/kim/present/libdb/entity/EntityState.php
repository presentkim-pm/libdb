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

use InvalidArgumentException;
use LogicException;

/**
 * The values and the changes of a managed entity, whose persisted properties were unset so that PHP routes every
 * access through the magic methods of {@link Entity}.
 *
 * @internal
 */
final class EntityState{
    /** @var array<string, mixed> property name => PHP value */
    private array $values;
    /** @var array<string, string> json properties: the JSON last sent to or read from the database */
    private array $snapshots = [];
    /** @var array<string, true> properties assigned since the last flush */
    private array $dirty = [];
    private bool $detached = false;

    /** @param array<string, mixed> $values */
    public function __construct(
        private readonly EntityStore $store,
        private readonly EntityMetadata $meta,
        array $values
    ){
        $this->values = $values;
        $this->takeSnapshots();
    }

    public function getStore() : EntityStore{
        return $this->store;
    }

    public function isDetached() : bool{
        return $this->detached;
    }

    /** After this the entity can still be read, but not changed. */
    public function detach() : void{
        $this->detached = true;
        $this->dirty = [];
    }

    public function has(string $name) : bool{
        return ($this->values[$name] ?? null) !== null;
    }

    public function getValue(string $name) : mixed{
        return $this->values[$name] ?? null;
    }

    /**
     * Returns the value by reference, so that `$entity->tags[] = "x"` changes the stored array. Arrays may be changed
     * that way, so reading one makes the entity a candidate of the next flush.
     *
     * @throws LogicException if the property is not persisted
     */
    public function &read(Entity $entity, string $name) : mixed{
        if(!array_key_exists($name, $this->values)){
            throw new LogicException("Undefined or inaccessible property " . $entity::class . "::$" . $name);
        }
        if(!$this->detached && ($this->meta->properties[$name] ?? null)?->isJson() === true){
            $this->store->markDirty($entity);
        }
        return $this->values[$name];
    }

    /**
     * @throws LogicException if the property is not persisted, is the id, or the entity is detached
     * @throws InvalidArgumentException if the value does not fit the property type
     */
    public function write(Entity $entity, string $name, mixed $value) : void{
        $property = $this->meta->properties[$name] ?? throw new LogicException(
            "Undefined or inaccessible property " . $entity::class . "::$" . $name
        );
        if($property->isId){
            throw new LogicException("The id " . $entity::class . "::$" . $name . " cannot be changed");
        }
        if($this->detached){
            throw new LogicException(
                $entity::class . " is detached (removed, or its transaction has ended) and cannot be changed"
            );
        }
        $value = $property->coerce($value, $entity::class);
        if($this->values[$name] === $value){
            return;
        }
        $this->values[$name] = $value;
        $this->dirty[$name] = true;
        $this->store->markDirty($entity);
    }

    /** Sets a value and marks it changed, for changes made to a plain entity while it was being inserted. */
    public function forceChange(string $name, mixed $value) : void{
        $this->values[$name] = $value;
        $this->dirty[$name] = true;
    }

    /**
     * Replaces every value with values from the database and forgets the changes.
     *
     * @param array<string, mixed> $values
     */
    public function reset(array $values) : void{
        $this->values = $values;
        $this->dirty = [];
        $this->takeSnapshots();
    }

    /**
     * Hands out the changed values and marks them as sent. Arrays changed in place are found by comparing their JSON.
     *
     * @return array<string, mixed> property name => value
     * @throws \JsonException if an array cannot be encoded
     */
    public function takeChanges() : array{
        $changed = $this->dirty;
        foreach($this->meta->jsonProperties as $property){
            $encoded = json_encode($this->values[$property->name] ?? null, JSON_THROW_ON_ERROR);
            if(($this->snapshots[$property->name] ?? null) !== $encoded){
                $changed[$property->name] = true;
                $this->snapshots[$property->name] = $encoded;
            }
        }
        $this->dirty = [];
        $values = [];
        foreach($changed as $name => $_){
            $values[$name] = $this->values[$name] ?? null;
        }
        return $values;
    }

    /**
     * Marks the properties as changed again after their UPDATE failed.
     *
     * @param list<string> $names
     */
    public function restoreChanges(array $names) : void{
        foreach($names as $name){
            $this->dirty[$name] = true;
        }
    }

    private function takeSnapshots() : void{
        foreach($this->meta->jsonProperties as $property){
            $this->snapshots[$property->name] = json_encode(
                $this->values[$property->name] ?? null,
                JSON_THROW_ON_ERROR
            );
        }
    }
}
