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

use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\schema\type\BoolType;
use kim\present\libdb\schema\type\ColumnType;
use kim\present\libdb\schema\type\FloatType;
use kim\present\libdb\schema\type\IntegerType;
use kim\present\libdb\schema\type\NullableType;

/**
 * A piece of SQL that evaluates to a value of type T: a column, a bound value, a comparison, an aggregate...
 * Expressions are immutable; every method that combines expressions returns a new one. Values you pass to the
 * comparison and arithmetic methods are never put into the SQL text: they are bound parameters, converted with the
 * type of the expression they are compared with, and a value of the wrong PHP type throws an `InvalidArgumentException`
 * right where you give it.
 *
 * @template-covariant T
 */
abstract class Expression{
    /**
     * Compiles this expression to SQL, adding the values it binds to $params in the order they appear in the SQL.
     */
    abstract public function compile(Dialect $dialect, ParamBag $params) : string;

    /**
     * Returns the type used to convert the values of this expression, or null if it has none.
     * Values are converted with it when they are bound next to this expression and when this expression is read from a row.
     *
     * @return ColumnType<T>|null
     */
    public function getValueType() : ?ColumnType{
        return null;
    }

    /**
     * Turns a PHP value into an expression that is compared with or assigned to this one.
     * Expressions are returned as they are, other values are bound as parameters converted with this expression's type.
     *
     * @template V of T
     * @param V|Expression<V> $value
     * @return Expression<mixed>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression
     */
    public function wrap(mixed $value) : Expression{
        if($value instanceof Expression){
            return $value;
        }
        $type = $this->getValueType();
        $literal = new Literal($value, $type);
        return $type === null ? $literal : $literal->prepare($this->describe());
    }

    /**
     * Returns what error messages call this expression when a value of the wrong type is given for it, such as
     * `users.coins`.
     */
    protected function describe() : string{
        return "This expression";
    }

    /**
     * Returns `this = other`. A plain value is bound as a parameter, an expression (another column, `Op::raw()`) is
     * compiled in place. Comparing with NULL never matches in SQL: use {@link isNull()} for that.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<bool>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function eq(mixed $other) : Expression{
        return $this->compare("=", $other);
    }

    /**
     * Returns `this <> other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<bool>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function neq(mixed $other) : Expression{
        return $this->compare("<>", $other);
    }

    /**
     * Returns `this < other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<bool>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function lt(mixed $other) : Expression{
        return $this->compare("<", $other);
    }

    /**
     * Returns `this <= other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<bool>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function lte(mixed $other) : Expression{
        return $this->compare("<=", $other);
    }

    /**
     * Returns `this > other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<bool>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function gt(mixed $other) : Expression{
        return $this->compare(">", $other);
    }

    /**
     * Returns `this >= other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<bool>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function gte(mixed $other) : Expression{
        return $this->compare(">=", $other);
    }

    /**
     * Returns `this BETWEEN low AND high`.
     *
     * @template V of T
     * @param V|Expression<V> $low
     * @param V|Expression<V> $high
     * @return Expression<bool>
     * @throws \InvalidArgumentException if a value does not have the PHP type of this expression (checked when it
     *                                  is given, not when the query runs)
     */
    public function between(mixed $low, mixed $high) : Expression{
        return new BetweenExpression($this, $this->wrap($low), $this->wrap($high));
    }

    /**
     * Returns `this IN (values...)`. An empty list is always false. Every value is a bound parameter, and the
     * database limits the parameters of one statement (65535 on MySQL, 32766 on SQLite 3.32 and newer, 999 on older
     * SQLite): libdb does not split a longer list for you, split it yourself.
     *
     * @template V of T
     * @param list<V> $values
     * @return Expression<bool>
     * @throws \InvalidArgumentException if a value does not have the PHP type of this expression (checked when it
     *                                  is given, not when the query runs)
     */
    public function inList(array $values) : Expression{
        return new InListExpression($this, array_map($this->wrap(...), $values), false);
    }

    /**
     * Returns `this NOT IN (values...)`. An empty list is always true.
     *
     * @template V of T
     * @param list<V> $values
     * @return Expression<bool>
     * @throws \InvalidArgumentException if a value does not have the PHP type of this expression (checked when it
     *                                  is given, not when the query runs)
     */
    public function notInList(array $values) : Expression{
        return new InListExpression($this, array_map($this->wrap(...), $values), true);
    }

    /**
     * Returns `this IS NULL`.
     *
     * @return Expression<bool>
     */
    public function isNull() : Expression{
        return new NullCheckExpression($this, false);
    }

    /**
     * Returns `this IS NOT NULL`.
     *
     * @return Expression<bool>
     */
    public function isNotNull() : Expression{
        return new NullCheckExpression($this, true);
    }

    /**
     * Returns `this LIKE pattern`, where `%` and `_` in the pattern are wildcards.
     * With $escape, that character in the pattern makes the next character literal: build the pattern for a user's
     * text with {@link Op::escapeLike()}, which escapes `%`, `_` and the escape character.
     *
     * @param string|null $escape one character, or null for none (MySQL still treats `\` as the escape character)
     *
     * @return Expression<bool>
     * @throws \InvalidArgumentException if $escape is not exactly one character
     */
    public function like(string $pattern, ?string $escape = null) : Expression{
        if($escape === null){
            return new BinaryExpression("LIKE", $this, new Literal($pattern), new BoolType());
        }
        if(strlen($escape) !== 1){
            throw new \InvalidArgumentException("The LIKE escape character must be exactly one byte");
        }
        return new LikeExpression($this, new Literal($pattern), $escape);
    }

    /**
     * Returns `this + other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<T>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function plus(mixed $other) : Expression{
        return new BinaryExpression("+", $this, $this->wrap($other), $this->getValueType());
    }

    /**
     * Returns `this - other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<T>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function minus(mixed $other) : Expression{
        return new BinaryExpression("-", $this, $this->wrap($other), $this->getValueType());
    }

    /**
     * Returns `this * other`.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<T>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function times(mixed $other) : Expression{
        return new BinaryExpression("*", $this, $this->wrap($other), $this->getValueType());
    }

    /**
     * Returns `this / other`. Integer operands use integer division on SQLite and MySQL's decimal division on MySQL.
     *
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<T>
     * @throws \InvalidArgumentException if the value does not have the PHP type of this expression (checked when
     *                                  it is given, not when the query runs)
     */
    public function div(mixed $other) : Expression{
        return new BinaryExpression("/", $this, $this->wrap($other), $this->getValueType());
    }

    /**
     * Returns `COUNT(this)`, the number of rows where this is not NULL.
     *
     * @return Expression<int>
     */
    public function count() : Expression{
        return new FunctionExpression("COUNT", $this, false, new IntegerType(true));
    }

    /**
     * Returns `COUNT(DISTINCT this)`.
     *
     * @return Expression<int>
     */
    public function countDistinct() : Expression{
        return new FunctionExpression("COUNT", $this, true, new IntegerType(true));
    }

    /**
     * Returns `SUM(this)`, which is NULL when there are no rows.
     *
     * @return Expression<T|null>
     */
    public function sum() : Expression{
        return new FunctionExpression("SUM", $this, false, $this->nullableValueType());
    }

    /**
     * Returns `AVG(this)`, which is NULL when there are no rows.
     *
     * @return Expression<float|null>
     */
    public function avg() : Expression{
        return new FunctionExpression("AVG", $this, false, new NullableType(new FloatType(true)));
    }

    /**
     * Returns `MIN(this)`, which is NULL when there are no rows.
     *
     * @return Expression<T|null>
     */
    public function min() : Expression{
        return new FunctionExpression("MIN", $this, false, $this->nullableValueType());
    }

    /**
     * Returns `MAX(this)`, which is NULL when there are no rows.
     *
     * @return Expression<T|null>
     */
    public function max() : Expression{
        return new FunctionExpression("MAX", $this, false, $this->nullableValueType());
    }

    /**
     * Returns an ascending ORDER BY term for this expression, for `orderBy()` of a query. NULLs sort first on SQLite
     * and MySQL.
     */
    public function asc() : OrderBy{
        return new OrderBy($this, false);
    }

    /**
     * Returns a descending ORDER BY term for this expression, for `orderBy()` of a query. NULLs sort last on SQLite
     * and MySQL.
     */
    public function desc() : OrderBy{
        return new OrderBy($this, true);
    }

    /**
     * @template V of T
     * @param V|Expression<V> $other
     * @return Expression<bool>
     */
    private function compare(string $operator, mixed $other) : Expression{
        return new BinaryExpression($operator, $this, $this->wrap($other), new BoolType());
    }

    /** @return NullableType<T>|null */
    private function nullableValueType() : ?NullableType{
        $type = $this->getValueType();
        return $type === null ? null : new NullableType($type);
    }
}
