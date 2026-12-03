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

use Throwable;

/**
 * Collects what went wrong in one flush, to report it in one exception that names the entities.
 *
 * @internal
 */
final class FlushReport{
    private const int LISTED = 5;

    /** @var list<Throwable> */
    private array $errors = [];
    /** @var list<string> */
    private array $dropped = [];
    /** @var list<string> */
    private array $retained = [];
    /** @var list<string> */
    private array $queued = [];
    /** Whether the context should schedule another flush. */
    public bool $retry = false;

    /** An error that is not about one entity. */
    public function error(Throwable $error) : void{
        $this->errors[] = $error;
    }

    /** An entity that was not written and is not kept: its INSERT failed for good. */
    public function dropped(string $description, Throwable $error) : void{
        $this->errors[] = $error;
        $this->dropped[] = $description;
    }

    /** An entity whose changes are kept, but not retried by themselves: its UPDATE was rejected. */
    public function retained(string $description, Throwable $error) : void{
        $this->errors[] = $error;
        $this->retained[] = $description;
    }

    /** An entity that is queued again and will be retried later. */
    public function queued(string $description, Throwable $error) : void{
        $this->errors[] = $error;
        $this->queued[] = $description;
        $this->retry = true;
    }

    public function isEmpty() : bool{
        return $this->errors === [];
    }

    /**
     * Returns what to throw, or null if everything went well. Errors that do not name an entity are thrown as they
     * are; the others are wrapped to name the entities.
     */
    public function toThrowable() : ?Throwable{
        if($this->errors === []){
            return null;
        }
        if($this->dropped === [] && $this->retained === [] && $this->queued === []){
            return $this->errors[0];
        }
        $parts = [];
        foreach([
            "dropped" => $this->dropped,
            "kept unsaved, saved again by the next flush() or save()" => $this->retained,
            "queued again, it will be retried by a later flush" => $this->queued
        ] as $label => $list){
            if($list !== []){
                $shown = array_slice($list, 0, self::LISTED);
                $more = count($list) - count($shown);
                $parts[] = count($list) . " " . $label . ": " . implode(", ", $shown)
                    . ($more > 0 ? " and " . $more . " more" : "");
            }
        }
        return new EntityFlushException(
            "Could not save every entity (" . implode("; ", $parts) . "). First error: " . $this->errors[0]->getMessage(),
            $this->dropped,
            $this->retained,
            $this->queued,
            $this->errors[0]
        );
    }
}
