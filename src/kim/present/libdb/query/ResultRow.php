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

/** One row returned by a {@link SelectQuery}, read by passing the expressions that were selected. */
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
     * Returns the value of an expression that was selected, converted to its PHP type.
     * A column is found by identity first, then by table and column name.
     *
     * @template T
     * @param Expression<T> $expression
     * @return T
     * @throws \InvalidArgumentException if the expression was not selected or has no result type
     */
    public function get(Expression $expression) : mixed{
        $alias = $this->findAlias($expression)
            ?? throw new \InvalidArgumentException("The expression was not selected by the query");
        $type = $expression->getValueType()
            ?? throw new \InvalidArgumentException("The expression has no result type, so its value cannot be read");
        return $type->fromDatabase($this->values[$alias] ?? null);
    }

    /**
     * Returns the values of the selected columns keyed by column name, as returned by the database.
     * Selected expressions that are not columns are left out.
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
