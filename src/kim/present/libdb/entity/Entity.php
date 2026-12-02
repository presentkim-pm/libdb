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

use Generator;
use kim\present\libdb\schema\Table;
use kim\present\libdb\SqlException;
use LogicException;

/**
 * A row of a table as an object. Read a column by its property name, and assign to it to change the row:
 * the change is sent as an UPDATE by the next flush (see {@link EntityRepository}). Entities are created by a
 * repository, never with `new`.
 *
 * Declare the columns of a subclass with `@property` and `@property-read` tags in its class doc comment so that static
 * analysis knows them. Property names are the names of the public column properties of the table class.
 */
abstract class Entity{
    private ?EntityStore $store = null;
    /** @var array<string, mixed> property name => PHP value */
    private array $values = [];
    /** @var array<string, true> names of the properties changed since the last flush */
    private array $dirty = [];
    private bool $deleted = false;
    private bool $creating = false;

    /**
     * Returns the class of the table this entity maps to. The table needs a constructor without required parameters.
     * Only tables with a single-column primary key are supported.
     *
     * @return class-string<Table>
     */
    abstract public static function getTableClass() : string;

    /**
     * Returns the value of a column.
     *
     * @throws LogicException if there is no such column, or it has not been set yet while creating the entity
     */
    public function __get(string $name) : mixed{
        $store = $this->requireStore();
        $store->getColumn($name);
        if(!array_key_exists($name, $this->values)){
            throw new LogicException("Property " . $name . " of " . static::class . " has not been set yet");
        }
        return $this->values[$name];
    }

    /**
     * Changes the value of a column. The row is updated by the next flush. Setting the value it already has does
     * nothing.
     *
     * @throws LogicException if there is no such column, the column is the primary key, or the entity is detached
     * @throws \InvalidArgumentException if the value does not fit the column type
     */
    public function __set(string $name, mixed $value) : void{
        $store = $this->requireStore();
        $this->assertAttached($store);
        $column = $store->getColumn($name);
        if(!$this->creating && $store->isPrimaryProperty($name)){
            throw new LogicException("The primary key " . $name . " of " . static::class . " cannot be changed");
        }
        try{
            $column->getType()->toDatabase($value);
        }catch(\Throwable $e){
            throw new \InvalidArgumentException(
                "Invalid value for " . static::class . "::$" . $name . ": " . $e->getMessage(),
                0,
                $e
            );
        }
        if(array_key_exists($name, $this->values) && $this->values[$name] === $value){
            return;
        }
        $this->values[$name] = $value;
        if(!$this->creating){
            $this->dirty[$name] = true;
            $store->markDirty($this);
        }
    }

    /** Returns whether the column exists and is not null. */
    public function __isset(string $name) : bool{
        $store = $this->requireStore();
        $store->getColumn($name);
        return ($this->values[$name] ?? null) !== null;
    }

    /** @throws LogicException always: a column cannot be removed */
    public function __unset(string $name) : void{
        throw new LogicException("Property " . $name . " of " . static::class . " cannot be unset, set it to null instead");
    }

    /**
     * Returns the value of the primary key.
     *
     * @throws LogicException if the entity is not attached or has no key yet
     */
    public function getId() : int|string{
        $id = $this->values[$this->requireStore()->getPrimaryProperty()] ?? null;
        return is_int($id) || is_string($id) ? $id : throw new LogicException("The entity has no id yet");
    }

    /** Returns whether there are changes that were not sent to the database yet. */
    public function isDirty() : bool{
        return $this->dirty !== [];
    }

    /** Returns whether the row was deleted through this entity. */
    public function isDeleted() : bool{
        return $this->deleted;
    }

    /**
     * Returns the values keyed by property name.
     *
     * @return array<string, mixed>
     */
    public function toArray() : array{
        return $this->values;
    }

    /**
     * Sends the changes of this entity now and waits for the result. Does nothing if there are none.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException if the update fails, the entity stays dirty then
     * @throws LogicException if the entity is deleted or detached
     */
    public function save() : Generator{
        $store = $this->requireStore();
        $this->assertAttached($store);
        yield from $store->flushEntity($this);
    }

    /**
     * Deletes the row. The entity is detached afterwards: changing it throws a LogicException.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity is deleted or detached
     */
    public function delete() : Generator{
        $store = $this->requireStore();
        $this->assertAttached($store);
        yield from $store->deleteEntity($this);
    }

    /**
     * Reloads the values from the database and drops the changes that were not saved. If the row no longer exists,
     * the entity becomes deleted.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException
     * @throws LogicException if the entity is deleted or detached
     */
    public function refresh() : Generator{
        $store = $this->requireStore();
        $this->assertAttached($store);
        yield from $store->refreshEntity($this);
    }

    /**
     * @internal called by the repository
     *
     * @param array<string, mixed> $values
     */
    public function attach(EntityStore $store, array $values, bool $creating) : void{
        $this->store = $store;
        $this->values = $values;
        $this->creating = $creating;
    }

    /**
     * @internal called by the repository
     *
     * @return array<string, mixed> the values set while creating
     */
    public function getCreatingValues() : array{
        return $this->values;
    }

    /**
     * @internal called by the repository after the INSERT
     *
     * @param array<string, mixed> $values
     */
    public function finishCreate(array $values) : void{
        $this->values = $values;
        $this->creating = false;
    }

    /**
     * Stores values loaded from the database, except the ones with unsaved changes.
     *
     * @internal called by the repository
     *
     * @param array<string, mixed> $values
     */
    public function mergeLoaded(array $values) : void{
        foreach($values as $name => $value){
            if(!isset($this->dirty[$name])){
                $this->values[$name] = $value;
            }
        }
    }

    /**
     * Hands out the changes and marks the entity clean.
     *
     * @internal called by the repository
     *
     * @return array<string, mixed> property name => value
     */
    public function takeChanges() : array{
        $changes = [];
        foreach($this->dirty as $name => $_){
            $changes[$name] = $this->values[$name] ?? null;
        }
        $this->dirty = [];
        return $changes;
    }

    /**
     * Marks the properties dirty again after a failed flush.
     *
     * @internal called by the repository
     *
     * @param list<string> $names
     */
    public function restoreChanges(array $names) : void{
        foreach($names as $name){
            $this->dirty[$name] = true;
        }
    }

    /**
     * Drops the changes and takes the values of the database.
     *
     * @internal called by the repository
     *
     * @param array<string, mixed> $values
     */
    public function resetTo(array $values) : void{
        $this->values = $values;
        $this->dirty = [];
    }

    /** @internal called by the repository */
    public function markDeleted() : void{
        $this->deleted = true;
        $this->dirty = [];
    }

    private function requireStore() : EntityStore{
        return $this->store ?? throw new LogicException(static::class . " must be created by an EntityRepository");
    }

    private function assertAttached(EntityStore $store) : void{
        if($this->deleted){
            throw new LogicException(static::class . " is deleted");
        }
        if($store->isClosed()){
            throw new LogicException(static::class . " is detached: its transaction has ended");
        }
    }
}
