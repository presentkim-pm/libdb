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

namespace kim\present\libdb\query;

/**
 * Finds the parts of a hand-written SQL string that are not code: quoted text, quoted names and comments.
 * MySQL and SQLite differ in what counts as one, so the dialect matters.
 *
 * @internal
 */
final class SqlScanner{
    private function __construct(){}

    /**
     * If a quoted text, quoted name or comment starts at $i, returns the offset just after its end (the end of the
     * SQL if it is not closed). Otherwise returns null.
     *
     * MySQL: backslash escapes inside quotes (not backticks), `#` comments, and `--` only starts a comment when
     * whitespace follows it (so `a--1` is `a - -1`). SQLite: no backslash escapes, `--` is always a comment.
     */
    public static function skipLiteral(string $sql, int $i, bool $mysql) : ?int{
        $char = $sql[$i];
        $next = $sql[$i + 1] ?? "";
        if($char === "'" || $char === '"' || $char === "`"){
            return self::findQuoteEnd($sql, $i, $mysql && $char !== "`");
        }
        $lineComment = ($char === "-" && $next === "-" && (!$mysql || self::isCommentSpace($sql[$i + 2] ?? "")))
            || ($mysql && $char === "#");
        if($lineComment){
            $end = strpos($sql, "\n", $i);
            return $end === false ? strlen($sql) : $end;
        }
        if($char === "/" && $next === "*"){
            $end = strpos($sql, "*/", $i + 2);
            return $end === false ? strlen($sql) : $end + 2;
        }
        return null;
    }

    /**
     * Returns the offsets of the `?` characters that are placeholders, which are those outside quotes and comments.
     *
     * @return list<int>
     */
    public static function placeholderOffsets(string $sql, bool $mysql) : array{
        $offsets = [];
        $length = strlen($sql);
        for($i = 0; $i < $length;){
            $end = self::skipLiteral($sql, $i, $mysql);
            if($end !== null){
                $i = $end;
                continue;
            }
            if($sql[$i] === "?"){
                $offsets[] = $i;
            }
            ++$i;
        }
        return $offsets;
    }

    /** Whether the character may follow `--` for it to start a MySQL comment (whitespace, control char or the end). */
    private static function isCommentSpace(string $char) : bool{
        return $char === "" || ord($char) <= 32;
    }

    private static function findQuoteEnd(string $sql, int $start, bool $backslashEscapes) : int{
        $quote = $sql[$start];
        $length = strlen($sql);
        for($i = $start + 1; $i < $length; ++$i){
            if($backslashEscapes && $sql[$i] === "\\"){
                ++$i;
            }elseif($sql[$i] === $quote){
                //a doubled quote is an escaped quote, which the next round treats as a new string right away
                return $i + 1;
            }
        }
        return $length;
    }
}
