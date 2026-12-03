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
 * What a transaction needs to know about an entity it touched, to give it back when the transaction ends. The state
 * before the transaction is the savepoint inside {@link EntityState}.
 *
 * @internal
 */
final class TransactionRecord{
    public bool $removed = false;

    /**
     * @param bool $created whether the transaction loaded or inserted the entity itself
     */
    public function __construct(
        private readonly Entity $entity,
        private readonly EntityState $state,
        private readonly EntityStore $owner,
        private readonly bool $created
    ){}

    public function finish(bool $committed) : void{
        $state = $this->state;
        $state->bind($this->owner);
        if($committed){
            $state->release();
            if($this->removed){
                $this->owner->dropGhost($this->entity, $state);
            }elseif(!$state->isDetached() && $state->hasUnsavedChanges()){
                $this->owner->markDirty($this->entity);
            }
            return;
        }
        if($this->created){
            $this->owner->forget($this->entity, $state, "its transaction was rolled back");
            return;
        }
        $state->rollback();
        if($this->removed){
            $this->owner->undoRemoval($this->entity, $state);
        }elseif(!$state->isDetached() && $state->hasUnsavedChanges()){
            $this->owner->markDirty($this->entity);
        }
    }
}
