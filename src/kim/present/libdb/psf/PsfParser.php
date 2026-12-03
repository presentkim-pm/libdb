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
 * Reads the SQL file format of libasynql, the part that plugins use most:
 *
 * ```
 * -- #! sqlite
 * -- #{ homes
 * -- #  { get
 * -- #    :owner string
 * -- #    :limit int 5
 * SELECT * FROM homes WHERE owner = :owner LIMIT :limit;
 * -- #  }
 * -- #}
 * ```
 *
 * Supported: `-- #! dialect` (optional), nested `-- #{ name` / `-- #}` groups (the name of a query is the names of its
 * groups joined with dots), `-- #&` to separate several statements of one query, and the variables
 * `-- #    :name type [default]` with the types `string`, `int`, `float` and `bool`, a `list:` prefix for a list
 * (`list:int`, used as `IN :ids`) and a `?` prefix for NULL (`?string`). The dialect is chosen per file: there are no
 * per-dialect variants inside a query (use one file for each dialect). Any other `-- #` directive is rejected as unknown;
 * `timestamp` variables and defaults of lists are not supported.
 *
 * @internal
 */
final class PsfParser{
    private function __construct(){}

    /**
     * @param string $dialect `sqlite` or `mysql`: a `-- #! ...` line of another dialect is an error
     *
     * @return array<string, NamedQuery> by full name
     * @throws InvalidArgumentException naming the line of the mistake
     */
    public static function parse(string $contents, string $dialect, string $source = "queries") : array{
        $lines = preg_split("/\R/", $contents);
        if($lines === false){
            throw new InvalidArgumentException($source . " is not valid text");
        }
        /** @var list<array{string, list<PsfParam>, list<string>, list<string>, bool, bool}> $stack name, params, statements, current lines, has child, has content */
        $stack = [];
        /** @var array<string, NamedQuery> $queries */
        $queries = [];
        foreach($lines as $index => $line){
            $number = $index + 1;
            $where = $source . " line " . $number . ": ";
            if(preg_match('/^\s*--\s*#(.*)$/', $line, $match) !== 1){
                if($stack === []){
                    $trimmed = trim($line);
                    if($trimmed !== "" && !str_starts_with($trimmed, "--")){
                        throw new InvalidArgumentException($where . "SQL outside of a query: " . $trimmed);
                    }
                }else{
                    $top = array_key_last($stack);
                    $stack[$top][3][] = $line;
                    if(trim($line) !== "" && !str_starts_with(trim($line), "--")){
                        $stack[$top][5] = true;
                    }
                }
                continue;
            }
            $directive = trim($match[1]);
            if($directive === ""){
                continue;
            }
            switch($directive[0]){
                case "!":
                    $declared = strtolower(trim(substr($directive, 1)));
                    if($declared !== $dialect){
                        throw new InvalidArgumentException($where . "this file is for the dialect \"" . $declared . "\", but it was loaded as \"" . $dialect . "\"");
                    }
                    break;
                case "{":
                    $name = trim(substr($directive, 1));
                    if(preg_match('/^[A-Za-z0-9_\-]+$/', $name) !== 1){
                        throw new InvalidArgumentException($where . "invalid query or group name \"" . $name . "\"");
                    }
                    if($stack !== []){
                        $top = array_key_last($stack);
                        if($stack[$top][5] || $stack[$top][1] !== []){
                            throw new InvalidArgumentException($where . "\"" . $name . "\" starts inside a query that has SQL or variables");
                        }
                        $stack[$top][4] = true;
                    }
                    $stack[] = [$name, [], [], [], false, false];
                    break;
                case "}":
                    if($stack === []){
                        throw new InvalidArgumentException($where . "} without a matching {");
                    }
                    $fullName = implode(".", array_column($stack, 0));
                    /** @var array{string, list<PsfParam>, list<string>, list<string>, bool, bool} $node */
                    $node = array_pop($stack);
                    $statements = $node[2];
                    $statements[] = implode("\n", $node[3]);
                    $statements = array_values(array_filter(
                        array_map(static fn(string $sql) : string => rtrim(trim($sql), "; \t\n\r"), $statements),
                        static fn(string $sql) : bool => $sql !== "" && !self::onlyComments($sql)
                    ));
                    if($statements === []){
                        if(!$node[4]){
                            throw new InvalidArgumentException($where . "the query " . $fullName . " has no SQL");
                        }
                        break;
                    }
                    if($node[4]){
                        throw new InvalidArgumentException($where . $fullName . " has both SQL and inner queries");
                    }
                    if(isset($queries[$fullName])){
                        throw new InvalidArgumentException($where . "the query " . $fullName . " is defined twice");
                    }
                    $params = [];
                    foreach($node[1] as $param){
                        $params[$param->name] = $param;
                    }
                    $queries[$fullName] = new NamedQuery($fullName, $statements, $params);
                    break;
                case ":":
                    if($stack === []){
                        throw new InvalidArgumentException($where . "a variable outside of a query");
                    }
                    $top = array_key_last($stack);
                    if($stack[$top][4]){
                        throw new InvalidArgumentException($where . "a variable in a group that has inner queries");
                    }
                    $param = self::parseParam($directive, $where);
                    foreach($stack[$top][1] as $other){
                        if($other->name === $param->name){
                            throw new InvalidArgumentException($where . "the variable :" . $param->name . " is declared twice");
                        }
                    }
                    $stack[$top][1][] = $param;
                    break;
                case "&":
                    if($stack === []){
                        throw new InvalidArgumentException($where . "-- #& outside of a query");
                    }
                    $top = array_key_last($stack);
                    $stack[$top][2][] = implode("\n", $stack[$top][3]);
                    $stack[$top][3] = [];
                    break;
                default:
                    throw new InvalidArgumentException($where . "unknown directive \"-- #" . $directive . "\"");
            }
        }
        if($stack !== []){
            throw new InvalidArgumentException($source . ": \"" . implode(".", array_column($stack, 0)) . "\" is never closed with }");
        }
        return $queries;
    }

    private static function onlyComments(string $sql) : bool{
        $lines = preg_split("/\R/", $sql);
        foreach($lines === false ? [] : $lines as $line){
            $line = trim($line);
            if($line !== "" && !str_starts_with($line, "--")){
                return false;
            }
        }
        return true;
    }

    private static function parseParam(string $directive, string $where) : PsfParam{
        if(preg_match('/^:([A-Za-z0-9_]+)\s+(list:)?(\?)?(string|int|float|bool)(?:\s+(.*))?$/', $directive, $m) !== 1){
            throw new InvalidArgumentException(
                $where . "cannot read the variable \"" . $directive . "\", expected `:name type [default]` with the type string, int, float or bool"
            );
        }
        $list = $m[2] === "list:";
        $nullable = $m[3] === "?";
        $type = $m[4];
        $rawDefault = isset($m[5]) ? trim($m[5]) : null;
        if($rawDefault === null || $rawDefault === ""){
            return new PsfParam($m[1], $type, $list, $nullable, false, null);
        }
        if($list){
            throw new InvalidArgumentException($where . "a list variable cannot have a default");
        }
        return new PsfParam($m[1], $type, false, $nullable, true, self::parseDefault($type, $nullable, $rawDefault, $where));
    }

    private static function parseDefault(string $type, bool $nullable, string $raw, string $where) : int|float|string|bool|null{
        if($nullable && strtolower($raw) === "null"){
            return null;
        }
        $value = match($type){
            "int" => preg_match('/^-?\d+$/', $raw) === 1 ? (int) $raw : null,
            "float" => is_numeric($raw) ? (float) $raw : null,
            "bool" => match(strtolower($raw)){
                "true", "1", "yes", "on" => true,
                "false", "0", "no", "off" => false,
                default => null
            },
            default => strlen($raw) >= 2 && $raw[0] === "\"" && str_ends_with($raw, "\"") ? substr($raw, 1, -1) : $raw
        };
        return $value ?? throw new InvalidArgumentException($where . "\"" . $raw . "\" is not a valid " . $type . " default");
    }
}
