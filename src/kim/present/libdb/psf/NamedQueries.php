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
use kim\present\libdb\DialectType;

/**
 * The named queries that were loaded for the dialect of a database.
 *
 * @internal
 */
final class NamedQueries{
    /** @var array<string, NamedQuery> */
    private array $queries = [];

    public function __construct(private readonly DialectType $dialect){}

    /**
     * Reads the PSF files and adds their queries. Only the file of the dialect of the database is read.
     *
     * @param array<string, string|resource|null> $files the contents (or an open stream, such as the result of
     *                                                   `PluginBase::getResource()`) by dialect name
     *
     * @throws InvalidArgumentException if the file is malformed, a query is defined twice, or no file fits the dialect
     */
    public function load(array $files) : void{
        $name = $this->dialect->value;
        $source = $files[$name] ?? throw new InvalidArgumentException(
            "No queries were given for the dialect \"" . $name . "\" (pass [\"sqlite\" => ..., \"mysql\" => ...])"
        );
        if(is_resource($source)){
            $contents = stream_get_contents($source);
            if($contents === false){
                throw new InvalidArgumentException("The " . $name . " queries could not be read");
            }
        }elseif(is_string($source)){
            $contents = $source;
        }else{
            throw new InvalidArgumentException("The " . $name . " queries must be the text of the file or an open stream");
        }
        $parsed = PsfParser::parse($contents, $name, $name . " queries");
        foreach($parsed as $queryName => $query){
            if(isset($this->queries[$queryName])){
                throw new InvalidArgumentException("The query " . $queryName . " was loaded already");
            }
        }
        $this->queries += $parsed;
    }

    /** @throws InvalidArgumentException if no such query was loaded */
    public function get(string $name) : NamedQuery{
        return $this->queries[$name] ?? throw new InvalidArgumentException(
            "No query named \"" . $name . "\" was loaded" . ($this->queries === [] ? " (call loadQueries() first)" : "")
        );
    }

    /** @return list<string> */
    public function names() : array{
        return array_keys($this->queries);
    }
}
