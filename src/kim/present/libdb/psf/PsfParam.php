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

namespace kim\present\libdb\psf;

use InvalidArgumentException;

/**
 * A variable of a named query: `-- #    :name type [default]`.
 *
 * @internal
 */
final readonly class PsfParam{
    /**
     * @param string $type     `string`, `int`, `float` or `bool`
     * @param bool   $list     whether the value is a list of that type (`list:string`)
     * @param bool   $nullable whether NULL is accepted (`?string`)
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $list,
        public bool $nullable,
        public bool $hasDefault,
        public int|float|string|bool|null $default
    ){}

    /** Returns `string`, `?int`, `list:float`, ... */
    public function describeType() : string{
        return ($this->list ? "list:" : "") . ($this->nullable ? "?" : "") . $this->type;
    }

    /**
     * Checks the value against the type.
     *
     * @param string $query the full name of the query, for the error message
     *
     * @return int|float|string|bool|null|list<int|float|string|bool|null>
     * @throws InvalidArgumentException if the value has the wrong type
     */
    public function convert(string $query, mixed $value) : int|float|string|bool|array|null{
        if($this->list){
            if(!is_array($value) || !array_is_list($value)){
                throw new InvalidArgumentException($this->where($query) . " expects a list of " . $this->type . ", " . get_debug_type($value) . " given");
            }
            $items = [];
            foreach($value as $item){
                $items[] = $this->scalar($query, $item);
            }
            return $items;
        }
        return $this->scalar($query, $value);
    }

    private function scalar(string $query, mixed $value) : int|float|string|bool|null{
        if($value === null && $this->nullable){
            return null;
        }
        $ok = match($this->type){
            "string" => is_string($value),
            "int" => is_int($value),
            "float" => is_float($value) || is_int($value),
            "bool" => is_bool($value),
            default => false
        };
        if(!$ok || !(is_string($value) || is_int($value) || is_float($value) || is_bool($value))){
            throw new InvalidArgumentException(
                $this->where($query) . " expects " . ($this->list ? "items of " : "") . $this->describeType()
                . ", " . get_debug_type($value) . " given"
            );
        }
        return $this->type === "float" ? (float) $value : $value;
    }

    private function where(string $query) : string{
        return $query . " :" . $this->name;
    }
}
