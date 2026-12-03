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
 * One named query of a PSF file: its SQL statements and the variables it takes.
 *
 * @internal
 */
final readonly class NamedQuery{
    /**
     * @param list<string>              $statements the SQL, one entry for each `-- #&` separated statement, never empty
     * @param array<string, PsfParam>   $params     the declared variables by name
     */
    public function __construct(
        public string $name,
        public array $statements,
        public array $params
    ){}

    /**
     * Checks the arguments against the declared variables and fills in the defaults.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, int|float|string|bool|null|list<int|float|string|bool|null>>
     * @throws InvalidArgumentException for an unknown or missing argument, or one of the wrong type
     */
    public function bind(array $args) : array{
        foreach($args as $key => $_){
            if(!isset($this->params[$key])){
                throw new InvalidArgumentException(
                    "The query " . $this->name . " has no variable :" . $key . ($this->params === []
                        ? " (it takes none)"
                        : " (it takes " . implode(", ", array_map(static fn(string $n) : string => ":" . $n, array_keys($this->params))) . ")")
                );
            }
        }
        $bound = [];
        foreach($this->params as $name => $param){
            if(array_key_exists($name, $args)){
                $bound[$name] = $param->convert($this->name, $args[$name]);
            }elseif($param->hasDefault){
                $bound[$name] = $param->default;
            }else{
                throw new InvalidArgumentException(
                    "Missing value for :" . $name . " of the query " . $this->name . " (" . $param->describeType() . ")"
                );
            }
        }
        return $bound;
    }
}
