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

use kim\present\libdb\DatabaseException;
use kim\present\libdb\SqlException;
use Throwable;

/**
 * Thrown by a flush that could not write every entity. It names the entities, so that nothing is lost silently, and
 * carries the first database error as its previous exception.
 *
 * The entities are sorted by what happened to them:
 * - dropped: the INSERT (or DELETE) was rejected for good or its outcome is unknown. A dropped INSERT is a plain
 *   object again, a dropped DELETE leaves the row and the entity alive;
 * - reverted: the UPDATE was rejected for good. The entity shows the values that were last saved again;
 * - queued: a temporary error (lock timeout, lost connection): the work is retried by itself;
 * - stale: the row had another version (`#[Version]`); the entity was reloaded and its change dropped;
 * - missing: the row does not exist any more; the entity is detached.
 */
final class EntityFlushException extends DatabaseException{
    /**
     * @internal created by libdb
     *
     * @param list<array{Entity, string}> $dropped  entity and description
     * @param list<array{Entity, string}> $reverted
     * @param list<array{Entity, string}> $queued
     * @param list<array{Entity, string}> $stale
     * @param list<array{Entity, string}> $missing
     */
    public function __construct(
        string $message,
        private readonly array $dropped,
        private readonly array $reverted,
        private readonly array $queued,
        private readonly array $stale = [],
        private readonly array $missing = [],
        ?Throwable $previous = null
    ){
        parent::__construct($message, $previous);
    }

    /**
     * Whether the first database error was a unique violation: the entity clashes with an existing row.
     */
    public function isUniqueViolation() : bool{
        $previous = $this->getPrevious();
        return $previous instanceof SqlException && $previous->isUniqueViolation();
    }

    /**
     * Entities whose INSERT or DELETE failed for good, or whose outcome is unknown. A dropped new entity is a plain
     * object again and is not retried: persist it again after fixing the cause.
     *
     * @return list<Entity>
     */
    public function getDroppedEntities() : array{
        return self::entities($this->dropped);
    }

    /**
     * Entities whose UPDATE was rejected for good. They show the values that were last saved again.
     *
     * @return list<Entity>
     */
    public function getRevertedEntities() : array{
        return self::entities($this->reverted);
    }

    /**
     * Entities that failed because of a temporary error (lock timeout, lost connection) and will be sent again.
     *
     * @return list<Entity>
     */
    public function getQueuedEntities() : array{
        return self::entities($this->queued);
    }

    /**
     * Entities whose row had another version. They were reloaded, and their change was dropped.
     *
     * @return list<Entity>
     */
    public function getStaleEntities() : array{
        return self::entities($this->stale);
    }

    /**
     * Entities whose row does not exist any more. They are detached.
     *
     * @return list<Entity>
     */
    public function getMissingEntities() : array{
        return self::entities($this->missing);
    }

    /**
     * Describes the entities whose INSERT the database rejected (they are dropped), such as `User{name="Steve"}`.
     *
     * @return list<string>
     */
    public function describeDropped() : array{
        return self::descriptions($this->dropped);
    }

    /**
     * Describes the entities whose UPDATE the database rejected: they show the last saved values again, such as `User{name="Steve"}`.
     *
     * @return list<string>
     */
    public function describeReverted() : array{
        return self::descriptions($this->reverted);
    }

    /**
     * Describes the entities that failed because of a temporary error and are queued again, such as `User{name="Steve"}`.
     *
     * @return list<string>
     */
    public function describeQueued() : array{
        return self::descriptions($this->queued);
    }

    /**
     * Describes the entities whose row was changed by someone else (a `#[Version]` mismatch), such as `User{name="Steve"}`.
     *
     * @return list<string>
     */
    public function describeStale() : array{
        return self::descriptions($this->stale);
    }

    /**
     * Describes the entities whose row does not exist any more: they are detached, such as `User{name="Steve"}`.
     *
     * @return list<string>
     */
    public function describeMissing() : array{
        return self::descriptions($this->missing);
    }

    /**
     * @param list<array{Entity, string}> $list
     *
     * @return list<Entity>
     */
    private static function entities(array $list) : array{
        return array_map(static fn(array $item) : Entity => $item[0], $list);
    }

    /**
     * @param list<array{Entity, string}> $list
     *
     * @return list<string>
     */
    private static function descriptions(array $list) : array{
        return array_map(static fn(array $item) : string => $item[1], $list);
    }
}
