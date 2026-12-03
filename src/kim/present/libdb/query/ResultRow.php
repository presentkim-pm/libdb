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

use kim\present\libdb\expr\Expression;
use kim\present\libdb\schema\Column;

/**
 * One row returned by a {@link SelectQuery}, read by passing the expressions that were selected:
 * `$row->get($users->name)`. The value comes back converted to the PHP type of the expression (a bool column gives a
 * bool, an enum column the enum case, a JSON column an array), so the types PHPStan sees are the types you get.
 */
final class ResultRow{
    /**
     * @internal created by the query
     *
     * @param list<Expression<mixed>>                 $selected expressions of the select list, the i-th has the alias `c<i>`
     * @param array<string, int|float|string|null>    $values   the row as returned by the database, keyed by alias
     */
    public function __construct(
        private readonly array $selected,
        private readonly array $values
    ){}

    /**
     * Returns the value of an expression that was selected, converted to its PHP type: NULL stays null for a nullable
     * column. A column is found by identity first, then by table and column name, so a column object of another
     * instance of the same table definition works too.
     *
     * @template T
     * @param Expression<T> $expression
     * @return T
     * @throws \InvalidArgumentException if the expression was not selected by the query (selected expressions are
     *                                  matched by object, or by table and column name for a column), or has no result
     *                                  type
     * @throws \UnexpectedValueException if the value the database returned cannot be converted to the type (a text that
     *                                  is not valid JSON in a JSON column, an unknown enum value)
     */
    public function get(Expression $expression) : mixed{
        $alias = $this->findAlias($expression)
            ?? throw new \InvalidArgumentException("The expression was not selected by the query");
        $type = $expression->getValueType()
            ?? throw new \InvalidArgumentException("The expression has no result type, so its value cannot be read");
        return $type->fromDatabase($this->values[$alias] ?? null);
    }

    /**
     * Returns the values of the selected columns keyed by column name, as returned by the database (not converted: a
     * bool is 0 or 1, an enum its backing value). Selected expressions that are not columns are left out, and when two
     * selected columns have the same name the later one wins.
     *
     * @return array<string, int|float|string|null>
     */
    public function toArray() : array{
        $array = [];
        foreach($this->selected as $index => $expression){
            if($expression instanceof Column){
                $array[$expression->getName()] = $this->values["c" . $index] ?? null;
            }
        }
        return $array;
    }

    /** @param Expression<mixed> $expression */
    private function findAlias(Expression $expression) : ?string{
        foreach($this->selected as $index => $selected){
            if($selected === $expression){
                return "c" . $index;
            }
        }
        if($expression instanceof Column){
            foreach($this->selected as $index => $selected){
                if(
                    $selected instanceof Column
                    && $selected->getName() === $expression->getName()
                    && $selected->getTable()->getName() === $expression->getTable()->getName()
                ){
                    return "c" . $index;
                }
            }
        }
        return null;
    }
}
