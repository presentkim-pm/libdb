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

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use kim\present\libdb\schema\Column;
use ReflectionProperty;

/**
 * One persisted property of an entity class and the column it is stored in.
 *
 * @internal built by {@link EntityMetadata}
 */
final readonly class EntityProperty{
    /**
     * @param Column<mixed>                  $column
     * @param class-string<\BackedEnum>|null $enumClass
     */
    public function __construct(
        public string $name,
        public Column $column,
        public PropertyKind $kind,
        public bool $nullable,
        public bool $isId,
        public bool $autoIncrement,
        public ?string $enumClass,
        public ReflectionProperty $reflection,
        public bool $readonly,
        public bool $counter = false,
        public bool $version = false
    ){}

    public function isJson() : bool{
        return $this->kind === PropertyKind::ARRAY;
    }

    public function isInitialized(Entity $entity) : bool{
        return $this->reflection->isInitialized($entity);
    }

    /** Sets the property of a plain entity, such as a readonly one of an entity that was created without its constructor. */
    public function initialize(Entity $entity, mixed $value) : void{
        $this->reflection->setValue($entity, $value);
    }

    /** Reads the property of a plain (not managed) entity. */
    public function read(Entity $entity) : mixed{
        return $this->reflection->getValue($entity);
    }

    /**
     * Checks that the value fits the property type, like assigning it to the typed property would, and returns it.
     * An int is accepted for a float property and converted.
     *
     * @throws InvalidArgumentException if the value does not fit
     */
    public function coerce(mixed $value, string $entityClass) : mixed{
        if($value === null){
            return $this->nullable ? null : throw $this->reject($entityClass, $value);
        }
        $fits = match($this->kind){
            PropertyKind::INT => is_int($value),
            PropertyKind::FLOAT => is_float($value) || is_int($value),
            PropertyKind::BOOL => is_bool($value),
            PropertyKind::STRING => is_string($value),
            PropertyKind::ARRAY => is_array($value),
            PropertyKind::ENUM => $this->enumClass !== null && $value instanceof $this->enumClass,
            PropertyKind::DATETIME => $value instanceof DateTimeImmutable
        };
        if(!$fits){
            throw $this->reject($entityClass, $value);
        }
        if($this->kind === PropertyKind::FLOAT && is_int($value)){
            return (float) $value;
        }
        if($this->kind === PropertyKind::ARRAY && $value !== []){
            try{
                json_encode($value, JSON_THROW_ON_ERROR);
            }catch(JsonException $e){
                throw new InvalidArgumentException(
                    "Invalid value for " . $entityClass . "::$" . $this->name . ": " . $e->getMessage(),
                    0,
                    $e
                );
            }
        }
        return $value;
    }

    private function reject(string $entityClass, mixed $value) : InvalidArgumentException{
        $expected = match($this->kind){
            PropertyKind::INT => "int",
            PropertyKind::FLOAT => "float",
            PropertyKind::BOOL => "bool",
            PropertyKind::STRING => "string",
            PropertyKind::ARRAY => "array",
            PropertyKind::ENUM => $this->enumClass ?? "enum",
            PropertyKind::DATETIME => DateTimeImmutable::class
        };
        return new InvalidArgumentException(
            $entityClass . "::$" . $this->name . " must be " . ($this->nullable ? "?" : "") . $expected
            . ", " . get_debug_type($value) . " given"
        );
    }
}
