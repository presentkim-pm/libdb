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
use kim\present\libdb\DatabaseClosedException;
use JsonException;
use LogicException;

/**
 * The values of one managed entity and what changed since the last flush.
 *
 * Besides the values it keeps `base`: what the database holds (or will hold when the writes in flight succeed) for
 * every column that was assigned once. A rejected UPDATE puts the rejected values back to it, and `discardChanges()`
 * puts the unsent changes back to it.
 *
 * @phpstan-type Savepoint array{values: array<string, mixed>, base: array<string, mixed>, dirty: array<string, true>, snapshots: array<string, string>, exposed: bool, detachedBecause: ?string}
 *
 * @internal
 */
final class EntityState{
    /** @var array<string, mixed> property name => PHP value */
    private array $values;
    /** @var array<string, string> json properties: the JSON last sent to or read from the database */
    private array $snapshots = [];
    /** @var array<string, mixed> other properties that were assigned once: the value the database holds (or will hold) */
    private array $base = [];
    /** @var array<string, true> properties assigned since the last take */
    private array $dirty = [];
    /** Whether an array was handed out by reference since the last take, so it may have been changed in place. */
    private bool $exposed = false;
    private ?string $detachedBecause = null;
    /** How many times {@link takeChanges()} handed out changes: the write number of the last one. */
    private int $takes = 0;
    /** @var array<string, int> property name => number of the last take that handed the property out */
    private array $takenAt = [];
    /** How many UPDATEs of this entity were taken and have no result yet. */
    private int $inFlight = 0;
    /** Whether the next finder that meets the entity reloads its row. */
    private bool $stale = false;
    /** @var Savepoint|null the state when a transaction took the entity, to go back to when it is rolled back */
    private ?array $savepoint = null;
    /** The sequence number of the last time a finder handed the entity out. */
    public int $handedOut = 0;
    /** The sequence number of the last load or save: an evict that comes after a later hand-out is refused. */
    public int $marked = 0;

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

    public function getDetachedReason() : ?string{
        return $this->detachedBecause;
    }

    /**
     * After this the entity can still be read, but not changed.
     *
     * @param string $reason what happened, as part of the error message: "removed", "evicted", "closed", ...
     */
    public function detach(string $reason) : void{
        $this->detachedBecause = $reason;
    }

    /** Makes a detached entity writable again: a removal that failed or was rolled back is undone. */
    public function reattach() : void{
        if($this->detachedBecause !== "closed"){
            $this->detachedBecause = null;
        }
    }

    public function isInFlight() : bool{
        return $this->inFlight > 0;
    }

    /** Makes the next finder that meets the entity read its row again. */
    public function invalidate() : void{
        $this->stale = true;
    }

    public function isStale() : bool{
        return $this->stale;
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
     * @throws LogicException if the property is not persisted, is the id or the version, or the entity is detached
     * @throws DatabaseClosedException if the database was closed
     * @throws InvalidArgumentException if the value does not fit the property type
     */
    public function write(Entity $entity, string $name, mixed $value) : void{
        $property = $this->meta->properties[$name] ?? throw new LogicException(
            "Undefined or inaccessible property " . $entity::class . "::$" . $name
        );
        if($property->isId){
            throw new LogicException("The id " . $entity::class . "::$" . $name . " cannot be changed");
        }
        if($property->version){
            throw new LogicException("The version " . $entity::class . "::$" . $name . " is managed by libdb");
        }
        if($this->detachedBecause === "closed"){
            throw new DatabaseClosedException("The database is closed: " . $entity::class . " can no longer be changed");
        }
        if($this->detachedBecause !== null){
            throw new LogicException($entity::class . " is detached (" . $this->detachedBecause . ") and cannot be changed");
        }
        if($property->isJson() && $this->values[$name] === $value){
            // the same array again: it was checked when it came in, so skip the JSON check
            return;
        }
        $value = $property->coerce($value, $entity::class);
        if($this->values[$name] === $value){
            return;
        }
        $this->rememberBase($name);
        $this->values[$name] = $value;
        $this->dirty[$name] = true;
        $this->store->markDirty($entity);
    }

    /** Sets a value and marks it changed, for changes made to a plain entity while it was being inserted. */
    public function forceChange(string $name, mixed $value) : void{
        $this->rememberBase($name);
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
        $this->base = [];
        $this->exposed = false;
        $this->stale = false;
        $this->takeSnapshots();
    }

    /**
     * Takes the values of a row that was read again, except for the properties that have unsent changes. Skipped
     * while an UPDATE is in flight: the row will hold the values of that UPDATE soon.
     *
     * @param array<string, mixed> $row every persisted property by name
     */
    public function merge(array $row) : void{
        if($this->inFlight > 0 || $this->detachedBecause !== null){
            return;
        }
        $this->stale = false;
        foreach($row as $name => $value){
            if(isset($this->dirty[$name]) || !isset($this->meta->properties[$name])){
                continue;
            }
            if($this->meta->properties[$name]->isJson()){
                if($this->exposed && ($this->snapshots[$name] ?? null) !== $this->encodeOrNull($this->values[$name] ?? null)){
                    continue;
                }
                $this->values[$name] = $value;
                $this->snapshots[$name] = $this->encodeOrNull($value) ?? "null";
                continue;
            }
            $this->values[$name] = $value;
            if(array_key_exists($name, $this->base)){
                $this->base[$name] = $value;
            }
        }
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
            if(($this->snapshots[$property->name] ?? null) !== $this->encodeOrNull($this->values[$property->name] ?? null)){
                return true;
            }
        }
        return false;
    }

    /**
     * Drops the changes that were not sent: the properties go back to what the database holds.
     */
    public function discardChanges() : void{
        foreach($this->meta->properties as $name => $property){
            if($property->isJson()){
                $snapshot = $this->snapshots[$name] ?? null;
                if((isset($this->dirty[$name]) || $this->exposed) && is_string($snapshot)
                    && $snapshot !== $this->encodeOrNull($this->values[$name] ?? null)
                ){
                    $this->values[$name] = json_decode($snapshot, true);
                }
            }elseif(isset($this->dirty[$name]) && array_key_exists($name, $this->base)){
                $this->values[$name] = $this->base[$name];
            }
        }
        $this->dirty = [];
        $this->exposed = false;
    }

    /**
     * Hands out the changed values and marks them as sent. Arrays changed in place are found by comparing their JSON,
     * but only if one was handed out by reference since the last time. Properties whose value is the one the database
     * holds are not part of it.
     *
     * @throws InvalidArgumentException naming the property, if an array cannot be encoded
     */
    public function takeChanges() : TakenChanges{
        $changed = $this->dirty;
        $exposed = $this->exposed;
        $previous = [];
        $encodedNow = [];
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
            $old = $this->snapshots[$name] ?? null;
            if($old === $encoded){
                unset($changed[$name]);
                continue;
            }
            $changed[$name] = true;
            $previous[$name] = $old;
            $encodedNow[$name] = $encoded;
        }
        foreach($encodedNow as $name => $encoded){
            $this->snapshots[$name] = $encoded;
        }
        $sent = [];
        foreach($changed as $name => $_){
            $value = $this->values[$name] ?? null;
            if(!$this->meta->properties[$name]->isJson()){
                $old = array_key_exists($name, $this->base) ? $this->base[$name] : $value;
                if($old === $value){
                    continue;
                }
                $previous[$name] = $old;
                $this->base[$name] = $value;
            }
            $sent[$name] = $value;
        }
        $this->dirty = [];
        $this->exposed = false;
        if($sent === []){
            return new TakenChanges([], [], $this->takes, null);
        }
        ++$this->takes;
        ++$this->inFlight;
        foreach($sent as $name => $_){
            $this->takenAt[$name] = $this->takes;
        }
        $version = $this->meta->version;
        return new TakenChanges(
            $sent,
            $previous,
            $this->takes,
            $version === null ? null : (is_int($this->values[$version->name] ?? null) ? $this->values[$version->name] : 0)
        );
    }

    /**
     * The UPDATE of the take ran but matched no row: nothing was written, so the version does not move on.
     */
    public function unmatched(TakenChanges $taken) : void{
        $this->inFlight = max(0, $this->inFlight - 1);
    }

    /**
     * The UPDATE of the take succeeded: the version moves on, and the properties that a later take wrote before this
     * one finished are marked again, because the database may now hold the older value of this write.
     *
     * @return bool whether something was marked, so the entity needs another flush
     */
    public function succeeded(TakenChanges $taken) : bool{
        $this->inFlight = max(0, $this->inFlight - 1);
        $version = $this->meta->version;
        if($version !== null && $taken->version !== null){
            $name = $version->name;
            if(is_int($this->values[$name] ?? null) && $this->values[$name] <= $taken->version){
                $this->values[$name] = $taken->version + 1;
            }
            if($this->savepoint !== null && ($this->savepoint["values"][$name] ?? null) === $taken->version){
                $this->savepoint["values"][$name] = $taken->version + 1;
            }
        }
        if($this->detachedBecause !== null){
            return false;
        }
        $marked = false;
        foreach($taken->sent as $name => $sent){
            if(($this->takenAt[$name] ?? 0) <= $taken->take || $this->meta->properties[$name]->counter){
                // a counter adds up whatever the order of the writes was
                continue;
            }
            // the database holds the value of this write now, so the current value differs from it again
            if($this->meta->properties[$name]->isJson()){
                $this->snapshots[$name] = $this->encodeOrNull($sent) ?? "null";
            }else{
                $this->base[$name] = $sent;
            }
            $this->dirty[$name] = true;
            $marked = true;
        }
        return $marked;
    }

    /**
     * The UPDATE failed for a temporary reason: the properties are marked again, to be sent by a later flush.
     */
    public function failedTemporarily(TakenChanges $taken) : void{
        $this->inFlight = max(0, $this->inFlight - 1);
        $this->requeueIn($this->base, $this->dirty, $this->snapshots, $taken);
        if($this->savepoint !== null){
            $this->requeueIn(
                $this->savepoint["base"],
                $this->savepoint["dirty"],
                $this->savepoint["snapshots"],
                $taken
            );
        }
    }

    /**
     * The UPDATE was rejected for good: the values it wanted to write are taken back, so that memory shows what the
     * database holds. A property that was assigned again since keeps its new value (it is sent by the next flush),
     * a counter loses the delta of the rejected write.
     */
    public function failedForGood(TakenChanges $taken) : void{
        $this->inFlight = max(0, $this->inFlight - 1);
        $this->revertIn($this->values, $this->base, $this->dirty, $this->snapshots, $taken);
        if($this->savepoint !== null){
            $this->revertIn(
                $this->savepoint["values"],
                $this->savepoint["base"],
                $this->savepoint["dirty"],
                $this->savepoint["snapshots"],
                $taken
            );
        }
    }

    /**
     * Copies the state, to put it back when a transaction is rolled back. Arrays are copied by value so that no
     * reference to them can change the copy.
     */
    public function begin() : void{
        $values = $this->values;
        foreach($this->meta->jsonProperties as $property){
            $copy = unserialize(serialize($values[$property->name] ?? null));
            $values[$property->name] = $copy;
        }
        $this->savepoint = [
            "values" => $values,
            "base" => $this->base,
            "dirty" => $this->dirty,
            "snapshots" => $this->snapshots,
            "exposed" => $this->exposed,
            "detachedBecause" => $this->detachedBecause
        ];
    }

    /** The transaction committed: the savepoint is not needed any more. */
    public function release() : void{
        $this->savepoint = null;
    }

    /**
     * The transaction was rolled back: puts the state of {@link begin()} back. A closed database stays closed.
     */
    public function rollback() : void{
        $savepoint = $this->savepoint;
        $this->savepoint = null;
        if($savepoint === null){
            return;
        }
        $this->values = $savepoint["values"];
        $this->base = $savepoint["base"];
        $this->dirty = $savepoint["dirty"];
        $this->snapshots = $savepoint["snapshots"];
        $this->exposed = $savepoint["exposed"];
        if($this->detachedBecause !== "closed"){
            $this->detachedBecause = $savepoint["detachedBecause"];
        }
    }

    /** Remembers what the database holds for a column before it is assigned for the first time. */
    private function rememberBase(string $name) : void{
        if(isset($this->meta->properties[$name]) && !$this->meta->properties[$name]->isJson()
            && !array_key_exists($name, $this->base)
        ){
            $this->base[$name] = $this->values[$name] ?? null;
        }
    }

    /**
     * @param array<string, mixed>  $base
     * @param array<string, true>   $dirty
     * @param array<string, string> $snapshots
     */
    private function requeueIn(array &$base, array &$dirty, array &$snapshots, TakenChanges $taken) : void{
        foreach($taken->sent as $name => $_){
            $dirty[$name] = true;
            if(($this->takenAt[$name] ?? 0) !== $taken->take){
                continue;
            }
            if($this->meta->properties[$name]->isJson()){
                $old = $taken->previous[$name] ?? null;
                if(is_string($old)){
                    $snapshots[$name] = $old;
                }
            }elseif(array_key_exists($name, $taken->previous)){
                $base[$name] = $taken->previous[$name];
            }
        }
    }

    /**
     * @param array<string, mixed>  $values
     * @param array<string, mixed>  $base
     * @param array<string, true>   $dirty
     * @param array<string, string> $snapshots
     */
    private function revertIn(array &$values, array &$base, array &$dirty, array &$snapshots, TakenChanges $taken) : void{
        foreach($taken->sent as $name => $sent){
            $latest = ($this->takenAt[$name] ?? 0) === $taken->take;
            $old = $taken->previous[$name] ?? null;
            $property = $this->meta->properties[$name];
            if($property->counter){
                $delta = TakenChanges::delta($sent, $old);
                $current = $values[$name] ?? 0;
                if(is_int($current) || is_float($current)){
                    $values[$name] = $current - $delta;
                }
                $baseValue = $base[$name] ?? null;
                if(is_int($baseValue) || is_float($baseValue)){
                    $base[$name] = $baseValue - $delta;
                }
            }elseif($property->isJson()){
                if(!isset($dirty[$name]) && is_string($old) && $this->encodeOrNull($values[$name] ?? null) === ($snapshots[$name] ?? null)){
                    $values[$name] = json_decode($old, true);
                }
                if($latest && is_string($old)){
                    $snapshots[$name] = $old;
                }
            }else{
                if(!isset($dirty[$name]) && ($values[$name] ?? null) === $sent){
                    $values[$name] = $old;
                }
                if($latest){
                    $base[$name] = $old;
                }
            }
        }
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
