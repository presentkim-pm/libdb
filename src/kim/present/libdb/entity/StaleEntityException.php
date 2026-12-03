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

/**
 * Thrown when an UPDATE of an entity with a `#[Version]` property found the row with another version: it was changed
 * by someone else (another server) after this server read it. The change of this server was not written; the entity
 * has been reloaded from the database, so it shows what the row holds now.
 */
final class StaleEntityException extends DatabaseException{
    /** @internal created by libdb */
    public function __construct(string $message, private readonly Entity $entity){
        parent::__construct($message);
    }

    /** The entity whose change was dropped. It shows the current values of the row. */
    public function getEntity() : Entity{
        return $this->entity;
    }
}
