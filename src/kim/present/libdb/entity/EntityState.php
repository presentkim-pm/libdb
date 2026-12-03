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
use JsonException;
use LogicException;

/**
 * The values of one managed entity and what changed since the last flush.
 *
 * @phpstan-type Captured array{values: array<string, mixed>, dirty: array<string, true>, snapshots: array<string, string>, detachedBecause: ?string}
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
    /** Whether an array was handed out by reference since the last flush, so it may have been changed in place. */
    private bool $exposed = false;
    private ?string $detachedBecause = null;
    /** How many times {@link takeChanges()} handed out changes: the write number of the last one. */
    private int $takes = 0;
    /** @var array<string, int> property name => number of the last take that handed the property out */
    private array $takenAt = [];

    /** @param array<string, mixed> $values */
    public function __construct(
        private EntityStore $store,
        private readonly EntityMetadata $meta,
        array $values
    ){
        $this->values = $values;
        $this->takeSnapshots();
    }

    public function getStore() : EntityStore{
        return $this->store;
    }

    /** Moves the entity to another store: a transaction takes it while it runs, and gives it back. */
    public function bind(EntityStore $store) : void{
        $this->store = $store;
    }

    public function isDetached() : bool{
        return $this->detachedBecause !== null;
    }

    /**
     * After this the entity can still be read, but not changed.
     *
     * @param string $reason what happened, as part of the error message: "removed", "evicted", "closed", ...
     */
    public function detach(string $reason) : void{
        $this->detachedBecause = $reason;
        $this->dirty = [];
        $this->exposed = false;
    }

    /** Makes a detached entity writable again, for a rolled back transaction that had removed it. */
    public function reattach() : void{
        $this->detachedBecause = null;
    }

    public function has(string $name) : bool{
        return ($this->values[$name] ?? null) !== null;
    }

    public function getValue(string $name) : mixed{
        return $this->values[$name] ?? null;
    }

    /**
     * Returns the value. An array of an entity that can be changed is returned by reference, so that
     * `$entity->tags[] = "x"` changes the stored array, and then the entity is a candidate of the next flush. Every
     * other value, and any value of a detached entity, is a copy: a reference to it cannot reach the stored value.
     *
     * @throws LogicException if the property is not persisted
     */
    public function &read(Entity $entity, string $name) : mixed{
        if(!array_key_exists($name, $this->values)){
            throw new LogicException("Undefined or inaccessible property " . $entity::class . "::$" . $name);
        }
        if($this->detachedBecause === null && is_array($this->values[$name])){
            $this->exposed = true;
            $this->store->markDirty($entity);
            return $this->values[$name];
        }
        $copy = $this->values[$name];
        return $copy;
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
        if($this->detachedBecause !== null){
            throw new LogicException(
                $this->detachedBecause === "closed"
                    ? "The database is closed: " . $entity::class . " can no longer be changed"
                    : $entity::class . " is detached (" . $this->detachedBecause . ") and cannot be changed"
            );
        }
        if($property->isJson() && $this->values[$name] === $value){
            // the same array again: it was checked when it came in, so skip the JSON check
            return;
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
        $this->exposed = false;
        $this->takeSnapshots();
    }

    /** Whether something was assigned, or an array that was handed out may differ from what was last sent. */
    public function hasUnsavedChanges() : bool{
        if($this->dirty !== []){
            return true;
        }
        if(!$this->exposed){
            return false;
        }
        foreach($this->meta->jsonProperties as $property){
            try{
                if(($this->snapshots[$property->name] ?? null) !== json_encode($this->values[$property->name] ?? null, JSON_THROW_ON_ERROR)){
                    return true;
                }
            }catch(JsonException){
                return true;
            }
        }
        return false;
    }

    /**
     * Hands out the changed values and marks them as sent. Arrays changed in place are found by comparing their JSON,
     * but only if one was handed out by reference since the last time.
     *
     * @return array<string, mixed> property name => value
     * @throws InvalidArgumentException naming the property, if an array cannot be encoded
     */
    public function takeChanges() : array{
        $changed = $this->dirty;
        $exposed = $this->exposed;
        foreach($this->meta->jsonProperties as $property){
            $name = $property->name;
            if(!$exposed && !isset($changed[$name])){
                continue;
            }
            try{
                $encoded = json_encode($this->values[$name] ?? null, JSON_THROW_ON_ERROR);
            }catch(JsonException $e){
                throw new InvalidArgumentException(
                    "Cannot save " . $this->meta->entityClass . "::$" . $name . ": " . $e->getMessage(),
                    0,
                    $e
                );
            }
            if(($this->snapshots[$name] ?? null) !== $encoded){
                $changed[$name] = true;
                $this->snapshots[$name] = $encoded;
            }
        }
        $this->dirty = [];
        $this->exposed = false;
        ++$this->takes;
        $values = [];
        foreach($changed as $name => $_){
            $values[$name] = $this->values[$name] ?? null;
            $this->takenAt[$name] = $this->takes;
        }
        return $values;
    }

    /** The write number of the last {@link takeChanges()}: ask for it right after taking, to tag that write. */
    public function lastTake() : int{
        return $this->takes;
    }

    /**
     * Marks the properties as changed again that a write which was built at `$take` may have overwritten with an
     * older value. That is the case when a later write took the same property before the first one finished, for
     * example a transaction that committed the entity while a flush of the database was still on its way: the
     * database now holds the older value of the earlier write. Writing the current value once more is harmless when
     * the later write won after all.
     *
     * @param list<string> $names the properties the finished write contained
     *
     * @return bool whether something was marked, so the entity needs another flush
     */
    public function remarkOverwritten(array $names, int $take) : bool{
        if($this->detachedBecause !== null){
            return false;
        }
        $marked = false;
        foreach($names as $name){
            if(($this->takenAt[$name] ?? 0) > $take){
                $this->dirty[$name] = true;
                $marked = true;
            }
        }
        return $marked;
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

    /**
     * Copies the state, to put it back when a transaction is rolled back. Arrays are kept as JSON so that no
     * reference to them can change the copy.
     *
     * @return Captured
     */
    public function capture() : array{
        $values = $this->values;
        foreach($this->meta->jsonProperties as $property){
            $values[$property->name] = $this->encodeOrNull($values[$property->name] ?? null);
        }
        return [
            "values" => $values,
            "dirty" => $this->dirty,
            "snapshots" => $this->snapshots,
            "detachedBecause" => $this->detachedBecause
        ];
    }

    /**
     * Puts back what {@link capture()} copied.
     *
     * @param Captured $captured
     */
    public function restore(array $captured) : void{
        $values = $captured["values"];
        foreach($this->meta->jsonProperties as $property){
            $encoded = $values[$property->name] ?? null;
            $values[$property->name] = is_string($encoded) ? json_decode($encoded, true) : null;
        }
        $this->values = $values;
        $this->dirty = $captured["dirty"];
        $this->snapshots = $captured["snapshots"];
        $this->exposed = false;
        $this->detachedBecause = $captured["detachedBecause"];
    }

    private function encodeOrNull(mixed $value) : ?string{
        try{
            return json_encode($value, JSON_THROW_ON_ERROR);
        }catch(JsonException){
            return null;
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
