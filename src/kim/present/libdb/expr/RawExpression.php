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
use kim\present\libdb\DialectType;
use kim\present\libdb\query\SqlScanner;
use kim\present\libdb\schema\type\ColumnType;

/**
 * A fragment of SQL written by hand, with `?` placeholders for its parameters.
 *
 * @template-covariant T
 * @extends Expression<T>
 *
 * @internal
 */
final class RawExpression extends Expression{
    /**
     * @param list<int|float|string|bool|null> $values values bound to the `?` placeholders in $sql
     * @param ColumnType<T>|null               $type   type of the result
     */
    public function __construct(
        private readonly string $sql,
        private readonly array $values,
        private readonly ?ColumnType $type
    ){
        //a `?` inside quotes or a comment is not a placeholder. What counts as one depends on the dialect, which is
        //only known at compile(), so the count is checked here only when the dialects agree on it
        $count = count($values);
        $sqliteCount = count(SqlScanner::placeholderOffsets($sql, false));
        $mysqlCount = count(SqlScanner::placeholderOffsets($sql, true));
        if($sqliteCount === $mysqlCount && $sqliteCount !== $count){
            throw new \InvalidArgumentException("Raw expression has a different number of placeholders and parameters");
        }
    }

    public function compile(Dialect $dialect, ParamBag $params) : string{
        $offsets = SqlScanner::placeholderOffsets($this->sql, $dialect->getType() === DialectType::MYSQL);
        if(count($offsets) !== count($this->values)){
            throw new \LogicException(
                "Raw expression has " . count($offsets) . " placeholders but " . count($this->values) . " parameters"
            );
        }
        $out = "";
        $last = 0;
        foreach($offsets as $index => $offset){
            $out .= substr($this->sql, $last, $offset - $last) . $params->add($this->values[$index]);
            $last = $offset + 1;
        }
        return $out . substr($this->sql, $last);
    }

    public function getValueType() : ?ColumnType{
        return $this->type;
    }
}
