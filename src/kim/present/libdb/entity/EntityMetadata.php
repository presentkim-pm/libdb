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

use BackedEnum;
use DateTimeImmutable;
use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Blob;
use kim\present\libdb\entity\attribute\CaseInsensitive;
use kim\present\libdb\entity\attribute\ColumnName;
use kim\present\libdb\entity\attribute\Counter;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Index;
use kim\present\libdb\entity\attribute\Json;
use kim\present\libdb\entity\attribute\Long;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Text;
use kim\present\libdb\entity\attribute\Transient;
use kim\present\libdb\entity\attribute\Unique;
use kim\present\libdb\entity\attribute\UniqueIndex;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\attribute\Version;
use kim\present\libdb\schema\Column as SchemaColumn;
use kim\present\libdb\schema\type\BoolType;
use kim\present\libdb\schema\type\ColumnType;
use kim\present\libdb\schema\type\EnumType;
use kim\present\libdb\schema\type\FloatType;
use kim\present\libdb\schema\type\IntegerType;
use kim\present\libdb\schema\type\JsonType;
use kim\present\libdb\schema\type\NullableType;
use kim\present\libdb\schema\type\StringType;
use kim\present\libdb\schema\type\TextType;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * What libdb knows about an entity class: its table and its persisted properties. Built once per class from the
 * public properties and their attributes.
 *
 * @internal
 */
final class EntityMetadata{
    /** @var array<class-string<Entity>, EntityMetadata> */
    private static array $cache = [];
    /** @var array<string, string> property name => the alias of its column in the select list of the entity query */
    public readonly array $aliases;
    /** @var array<string, int> property name => position in the declaration order */
    public readonly array $order;

    /**
     * @param class-string<Entity>           $entityClass
     * @param array<string, EntityProperty>  $properties property name => property, in declaration order
     * @param list<EntityProperty>           $jsonProperties
     * @param ReflectionClass<Entity>        $reflection
     */
    private function __construct(
        public readonly string $entityClass,
        public readonly EntityTable $table,
        public readonly array $properties,
        public readonly EntityProperty $id,
        public readonly array $jsonProperties,
        private readonly ReflectionClass $reflection,
        public readonly ?EntityProperty $version,
        public readonly bool $hasCounters
    ){
        $aliases = [];
        $index = 0;
        foreach($properties as $name => $_){
            $aliases[$name] = "c" . $index++;
        }
        $this->aliases = $aliases;
        $this->order = array_flip(array_keys($properties));
    }

    /**
     * Returns the metadata of the class, built on first use.
     *
     * @param class-string<Entity> $entityClass
     *
     * @throws LogicException if the class cannot be mapped, the message names the property
     */
    public static function of(string $entityClass) : self{
        return self::$cache[$entityClass] ??= self::build($entityClass);
    }

    /** Creates an instance without running its constructor. */
    public function instantiate() : Entity{
        return $this->reflection->newInstanceWithoutConstructor();
    }

    /**
     * @param class-string<Entity> $entityClass
     */
    private static function build(string $entityClass) : self{
        $reflection = new ReflectionClass($entityClass);
        if($reflection->isAbstract()){
            throw new LogicException($entityClass . " is abstract and cannot be an entity");
        }
        $tableAttribute = ($reflection->getAttributes(TableName::class)[0] ?? null)?->newInstance();
        $table = new EntityTable($tableAttribute->name ?? self::snakeCase($reflection->getShortName()));

        $properties = [];
        $id = null;
        $version = null;
        $hasCounters = false;
        $singleIndexes = [];
        $singleUnique = [];
        $groupIndexes = [];
        $groupUnique = [];

        foreach($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property){
            if($property->isStatic() || $property->getAttributes(Transient::class) !== []){
                continue;
            }
            $where = $entityClass . "::$" . $property->getName();
            $isId = $property->getAttributes(Id::class) !== [];
            $autoIncrement = $property->getAttributes(AutoIncrement::class) !== [];
            if($property->isReadOnly() && !$isId){
                throw new LogicException($where . " is readonly: only the #[Id] property may be readonly");
            }
            if($autoIncrement && !$isId){
                throw new LogicException($where . " has #[AutoIncrement] without #[Id]");
            }

            $type = $property->getType();
            if(!$type instanceof ReflectionNamedType){
                throw new LogicException(
                    $where . " needs a single declared type (or a nullable one) to be stored, or mark it #[Transient]"
                );
            }
            $nullable = $type->allowsNull();
            if($isId && $nullable){
                throw new LogicException($where . " is the #[Id] and must not be nullable");
            }
            $typeName = $type->getName();
            $enumClass = null;
            if(is_subclass_of($typeName, BackedEnum::class)){
                $kind = PropertyKind::ENUM;
                $enumClass = $typeName;
            }else{
                $kind = match($typeName){
                    "int" => PropertyKind::INT,
                    "float" => PropertyKind::FLOAT,
                    "bool" => PropertyKind::BOOL,
                    "string" => PropertyKind::STRING,
                    "array" => PropertyKind::ARRAY,
                    DateTimeImmutable::class => PropertyKind::DATETIME,
                    default => throw new LogicException(
                        $where . " has the type " . $typeName . ", which cannot be stored. Use int, float, bool, "
                        . "string, array, DateTimeImmutable, a backed enum or their nullable forms, or mark it #[Transient]"
                    )
                };
            }
            if($autoIncrement && $kind !== PropertyKind::INT){
                throw new LogicException($where . " has #[AutoIncrement] and must be an int");
            }

            $isVersion = $property->getAttributes(Version::class) !== [];
            $isCounter = $property->getAttributes(Counter::class) !== [];
            if($isVersion && ($kind !== PropertyKind::INT || $nullable || $isId)){
                throw new LogicException($where . " has #[Version] and must be a non-nullable int that is not the #[Id]");
            }
            if($isVersion && $version !== null){
                throw new LogicException($entityClass . " has more than one #[Version] property");
            }
            if($isCounter && (($kind !== PropertyKind::INT && $kind !== PropertyKind::FLOAT) || $nullable || $isId || $isVersion)){
                throw new LogicException($where . " has #[Counter] and must be a non-nullable int or float");
            }
            if($property->getAttributes(CaseInsensitive::class) !== [] && $kind !== PropertyKind::STRING){
                throw new LogicException($where . " has #[CaseInsensitive] but is not a string");
            }

            $columnType = self::columnType($property, $where, $kind, $enumClass);
            if($nullable){
                $columnType = new NullableType($columnType);
            }
            $renamed = ($property->getAttributes(ColumnName::class)[0] ?? null)?->newInstance();
            $columnName = $renamed->name ?? $property->getName();
            $column = $table->addColumn($columnName, $columnType);
            if($property->getAttributes(CaseInsensitive::class) !== []){
                $column->caseInsensitive();
            }
            if($isId){
                if($id !== null){
                    throw new LogicException($entityClass . " has more than one #[Id] property");
                }
                $column->primaryKey();
                if($autoIncrement){
                    $column->autoIncrement();
                }
            }
            if($property->getAttributes(Unique::class) !== []){
                $column->unique();
            }
            //TEXT and BLOB columns get no SQL default (MySQL rejects one): inserts always send the PHP default
            if(
                $property->hasDefaultValue()
                && $property->getAttributes(Text::class) === []
                && $property->getAttributes(Blob::class) === []
            ){
                $default = $property->getDefaultValue();
                if(
                    is_int($default) || is_float($default) || is_string($default) || is_bool($default)
                    || $default instanceof BackedEnum
                ){
                    $column->default($default);
                }
            }
            foreach($property->getAttributes(Index::class) as $attribute){
                $group = $attribute->newInstance()->group;
                if($group === null){
                    $singleIndexes[] = $column;
                }else{
                    $groupIndexes[$group][] = $column;
                }
            }
            foreach($property->getAttributes(UniqueIndex::class) as $attribute){
                $group = $attribute->newInstance()->group;
                if($group === null){
                    $singleUnique[] = $column;
                }else{
                    $groupUnique[$group][] = $column;
                }
            }

            $entityProperty = new EntityProperty(
                $property->getName(),
                $column,
                $kind,
                $nullable,
                $isId,
                $autoIncrement,
                $enumClass,
                $property,
                $property->isReadOnly(),
                $isCounter,
                $isVersion
            );
            $properties[$property->getName()] = $entityProperty;
            $hasCounters = $hasCounters || $isCounter;
            if($isVersion){
                $version = $entityProperty;
            }
            if($isId){
                $id = $entityProperty;
            }
        }

        if($id === null){
            throw new LogicException($entityClass . " needs exactly one property with #[Id]");
        }
        foreach($singleIndexes as $column){
            $table->addIndex(false, $column);
        }
        foreach($groupIndexes as $columns){
            $table->addIndex(false, ...$columns);
        }
        foreach($singleUnique as $column){
            $table->addIndex(true, $column);
        }
        foreach($groupUnique as $columns){
            $table->addIndex(true, ...$columns);
        }

        return new self(
            $entityClass,
            $table,
            $properties,
            $id,
            array_values(array_filter($properties, static fn(EntityProperty $property) : bool => $property->isJson())),
            $reflection,
            $version,
            $hasCounters
        );
    }

    /**
     * @param class-string<BackedEnum>|null $enumClass
     *
     * @return ColumnType<mixed>
     */
    private static function columnType(
        ReflectionProperty $property,
        string $where,
        PropertyKind $kind,
        ?string $enumClass
    ) : ColumnType{
        $varchar = ($property->getAttributes(Varchar::class)[0] ?? null)?->newInstance();
        $text = $property->getAttributes(Text::class) !== [];
        $blob = $property->getAttributes(Blob::class) !== [];
        $json = $property->getAttributes(Json::class) !== [];
        $long = $property->getAttributes(Long::class) !== [];
        $stringAttributes = ($varchar !== null ? 1 : 0) + ($text ? 1 : 0) + ($blob ? 1 : 0);

        if($kind !== PropertyKind::STRING && $stringAttributes > 0){
            throw new LogicException(
                $where . " has a string attribute (#[Varchar], #[Text] or #[Blob]) but is not a string"
            );
        }
        if($stringAttributes > 1){
            throw new LogicException($where . " has more than one of #[Varchar], #[Text] and #[Blob]");
        }
        if($json && $kind !== PropertyKind::ARRAY){
            throw new LogicException($where . " has #[Json] but is not an array");
        }
        if($long && $kind !== PropertyKind::INT){
            throw new LogicException($where . " has #[Long] but is not an int");
        }

        return match($kind){
            PropertyKind::INT => new IntegerType($long),
            PropertyKind::FLOAT => new FloatType(true),
            PropertyKind::BOOL => new BoolType(),
            PropertyKind::STRING => match(true){
                $text => new TextType(),
                $blob => new TextType(true),
                default => new StringType($varchar->length ?? 255)
            },
            PropertyKind::ARRAY => new JsonType(),
            PropertyKind::ENUM => new EnumType($enumClass ?? throw new LogicException($where . " has no enum class")),
            PropertyKind::DATETIME => new DateTimeType()
        };
    }

    private static function snakeCase(string $name) : string{
        return strtolower((string) preg_replace("/(?<!^)[A-Z]/", "_$0", $name));
    }
}
