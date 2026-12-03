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

namespace kim\present\libdb\expr;

use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\type\BoolType;
use kim\present\libdb\schema\type\IntegerType;
use kim\present\libdb\schema\type\MixedType;

/** Static helpers that build expressions which do not belong to a single operand. */
final class Op{
    private function __construct(){}

    /**
     * Returns true when every condition is true. Without conditions it is always true.
     *
     * @param Expression<bool> ...$conditions
     * @return Expression<bool>
     */
    public static function and(Expression ...$conditions) : Expression{
        return self::logical("AND", array_values($conditions));
    }

    /**
     * Returns true when any condition is true. Without conditions it is always false.
     *
     * @param Expression<bool> ...$conditions
     * @return Expression<bool>
     */
    public static function or(Expression ...$conditions) : Expression{
        return self::logical("OR", array_values($conditions));
    }

    /**
     * Returns the negation of the condition.
     *
     * @param Expression<bool> $condition
     * @return Expression<bool>
     */
    public static function not(Expression $condition) : Expression{
        return new NotExpression($condition);
    }

    /**
     * Binds a PHP value as a query parameter.
     *
     * @template T
     * @param T $value
     * @return Expression<T>
     */
    public static function literal(mixed $value) : Expression{
        return new Literal($value);
    }

    /**
     * Writes a fragment of SQL by hand. Every `?` in it (outside quotes and comments) is a placeholder for the value at the same position of $params.
     * The result is not typed: its value is returned as the database returned it. Never put user text into $sql, pass
     * it in $params.
     *
     * @param list<int|float|string|bool|null> $params
     * @return Expression<mixed>
     */
    public static function raw(string $sql, array $params = []) : Expression{
        return new RawExpression($sql, $params, new MixedType());
    }

    /**
     * Escapes the characters of a text that are wildcards in a LIKE pattern (`%`, `_`) and the escape character itself,
     * so that the text matches literally. Use it with `like($pattern, escape: "\\")` (the default escape character):
     * `$name->like(Op::escapeLike($prefix) . "%", escape: "\\")`.
     *
     * @param string $escape the escape character, one character
     *
     * @throws \InvalidArgumentException if $escape is not exactly one character
     */
    public static function escapeLike(string $text, string $escape = "\\") : string{
        if(strlen($escape) !== 1){
            throw new \InvalidArgumentException("The LIKE escape character must be exactly one byte");
        }
        return str_replace([$escape, "%", "_"], [$escape . $escape, $escape . "%", $escape . "_"], $text);
    }

    /**
     * Returns `COUNT(*)`.
     *
     * @return Expression<int>
     */
    public static function countAll() : Expression{
        return new RawExpression("COUNT(*)", [], new IntegerType(true));
    }

    /**
     * Returns the value proposed for insertion in an upsert, for use on the right side of {@link \kim\present\libdb\query\UpsertQuery::update()}.
     *
     * @template T
     * @param Column<T> $column
     * @return Expression<T>
     */
    public static function excluded(Column $column) : Expression{
        return new ExcludedExpression($column);
    }

    /**
     * @param list<Expression<bool>> $conditions
     * @return Expression<bool>
     */
    private static function logical(string $operator, array $conditions) : Expression{
        return match(count($conditions)){
            0 => new RawExpression($operator === "AND" ? "(1 = 1)" : "(1 = 0)", [], new BoolType()),
            1 => $conditions[0],
            default => new LogicalExpression($operator, $conditions)
        };
    }
}
