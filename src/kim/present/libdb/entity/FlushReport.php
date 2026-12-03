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

use Closure;
use Generator;
use Throwable;

/**
 * Collects what went wrong in one flush, to report it in one exception that names the entities.
 *
 * @internal
 */
final class FlushReport{
    private const int LISTED = 5;
    private const array LABELS = [
        "dropped" => "dropped",
        "reverted" => "reverted to the last saved values",
        "queued" => "queued again, it will be retried by a later flush",
        "stale" => "stale (their row has another version; reloaded)",
        "missing" => "missing (their row is gone; detached)"
    ];

    /** @var list<Throwable> */
    private array $errors = [];
    /** @var array<string, list<array{Entity, string}>> */
    private array $lists = ["dropped" => [], "reverted" => [], "queued" => [], "stale" => [], "missing" => []];
    /** @var list<Closure():Generator<mixed, mixed, mixed, void>> checks to run after the results were processed */
    private array $followUps = [];
    /** Whether the context should schedule another flush. */
    public bool $retry = false;

    /** An error that is not about one entity. */
    public function error(Throwable $error) : void{
        $this->errors[] = $error;
    }

    /** An entity that was not written and is not kept: its INSERT or DELETE failed for good. */
    public function dropped(Entity $entity, string $description, Throwable $error) : void{
        $this->add("dropped", $entity, $description, $error);
    }

    /** An entity whose UPDATE was rejected: its values are back at the last saved ones. */
    public function reverted(Entity $entity, string $description, Throwable $error) : void{
        $this->add("reverted", $entity, $description, $error);
    }

    /** An entity that is queued again and will be retried later. */
    public function queued(Entity $entity, string $description, Throwable $error) : void{
        $this->add("queued", $entity, $description, $error);
        $this->retry = true;
    }

    /** An entity whose row has another version. */
    public function stale(Entity $entity, string $description, Throwable $error) : void{
        $this->add("stale", $entity, $description, $error);
    }

    /** An entity whose row does not exist. */
    public function missing(Entity $entity, string $description, Throwable $error) : void{
        $this->add("missing", $entity, $description, $error);
    }

    /**
     * Asks for a check that needs queries, such as looking up the rows of UPDATEs that matched nothing. It runs while
     * the flush still holds the lock.
     *
     * @param Closure():Generator<mixed, mixed, mixed, void> $followUp
     */
    public function after(Closure $followUp) : void{
        $this->followUps[] = $followUp;
    }

    /**
     * @return list<Closure():Generator<mixed, mixed, mixed, void>>
     */
    public function takeFollowUps() : array{
        $followUps = $this->followUps;
        $this->followUps = [];
        return $followUps;
    }

    public function isEmpty() : bool{
        return $this->errors === [];
    }

    /**
     * Returns what to throw, or null if everything went well. Errors that do not name an entity are thrown as they
     * are; the others are wrapped to name the entities. One stale entity alone is a {@link StaleEntityException}.
     */
    public function toThrowable() : ?Throwable{
        if($this->errors === []){
            return null;
        }
        $named = 0;
        foreach($this->lists as $list){
            $named += count($list);
        }
        if($named === 0){
            return $this->errors[0];
        }
        if($named === 1 && count($this->errors) === 1 && $this->errors[0] instanceof StaleEntityException){
            return $this->errors[0];
        }
        $parts = [];
        foreach(self::LABELS as $key => $label){
            $list = $this->lists[$key];
            if($list !== []){
                $shown = array_map(static fn(array $item) : string => $item[1], array_slice($list, 0, self::LISTED));
                $more = count($list) - count($shown);
                $parts[] = count($list) . " " . $label . ": " . implode(", ", $shown)
                    . ($more > 0 ? " and " . $more . " more" : "");
            }
        }
        return new EntityFlushException(
            "Could not save every entity (" . implode("; ", $parts) . "). First error: " . $this->errors[0]->getMessage(),
            $this->lists["dropped"],
            $this->lists["reverted"],
            $this->lists["queued"],
            $this->lists["stale"],
            $this->lists["missing"],
            $this->errors[0]
        );
    }

    private function add(string $key, Entity $entity, string $description, Throwable $error) : void{
        $this->errors[] = $error;
        $this->lists[$key][] = [$entity, $description];
    }
}
