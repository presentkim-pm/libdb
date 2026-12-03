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

use RuntimeException;
use Throwable;

/**
 * Thrown by a flush that could not write every entity. It names the entities, so that nothing is lost silently, and
 * carries the first database error as its previous exception.
 */
final class EntityFlushException extends RuntimeException{
    /**
     * @internal created by libdb
     *
     * @param list<string> $dropped  entities that were not inserted and are no longer queued
     * @param list<string> $retained entities with changes that stay unsaved until the next flush() or save()
     * @param list<string> $queued   entities that are queued again and retried automatically with a growing delay
     */
    public function __construct(
        string $message,
        private readonly array $dropped,
        private readonly array $retained,
        private readonly array $queued,
        ?Throwable $previous = null
    ){
        parent::__construct($message, 0, $previous);
    }

    /**
     * Entities whose INSERT failed for good, or whose outcome is unknown. They are plain objects again and are not
     * retried: persist them again after fixing the cause.
     *
     * @return list<string> descriptions such as `User{name="Steve"}`
     */
    public function getDropped() : array{
        return $this->dropped;
    }

    /**
     * Entities whose UPDATE was rejected. Their changes are kept and sent again by the next explicit flush or save.
     *
     * @return list<string>
     */
    public function getRetained() : array{
        return $this->retained;
    }

    /**
     * Entities that failed because of a temporary error (lock timeout, lost connection) and will be sent again.
     *
     * @return list<string>
     */
    public function getQueued() : array{
        return $this->queued;
    }
}
