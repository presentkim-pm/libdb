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

/**
 * What a transaction needs to know about an entity it touched, to give it back when the transaction ends.
 *
 * @phpstan-import-type Captured from EntityState
 *
 * @internal
 */
final class TransactionRecord{
    public bool $removed = false;

    /**
     * @param Captured|null $captured the state before the transaction, null for an entity the transaction loaded or
     *                                inserted itself
     */
    public function __construct(
        private readonly Entity $entity,
        private readonly EntityState $state,
        private readonly EntityStore $owner,
        private readonly ?array $captured,
        private readonly bool $created
    ){}

    public function finish(bool $committed) : void{
        $state = $this->state;
        if($committed){
            if(!$state->isDetached()){
                $state->bind($this->owner);
                if($state->hasUnsavedChanges()){
                    $this->owner->markDirty($this->entity);
                }
            }
            return;
        }
        if($this->created || $this->captured === null){
            $state->bind($this->owner);
            $this->owner->forget($this->entity, $state, "its transaction was rolled back");
            return;
        }
        $state->restore($this->captured);
        $state->bind($this->owner);
        if($this->removed){
            $this->owner->restoreIdentity($this->entity, $state);
        }
        if($state->hasUnsavedChanges()){
            $this->owner->markDirty($this->entity);
        }
    }
}
