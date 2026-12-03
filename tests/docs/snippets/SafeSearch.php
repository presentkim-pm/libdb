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

namespace kim\present\libdb\tests\docs\snippets;

use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\expr\Op;
use kim\present\libdb\tests\dsl\Users;

/** The safe way to search with text a player typed, in docs/security.md. The page shows the marked region, as it is. */
final class SafeSearch{
    //# begin search
    /**
     * `/top <prefix> [name|coins]`: the names that start with what the player typed, sorted by a column the player picked.
     *
     * @return Generator<mixed, mixed, mixed, list<string>>
     */
    public static function byPrefix(Database $db, Users $users, string $typed, string $sortBy) : Generator{
        // an identifier is never data: the player picks a word, your code picks the column
        $column = match($sortBy){
            "name" => $users->name,
            "coins" => $users->coins,
            default => throw new InvalidArgumentException("Sort by name or coins")
        };
        $rows = yield from $db->select($users)
            // the text is a bound value, and escapeLike() makes "%" and "_" match themselves
            ->where($users->name->like(Op::escapeLike($typed) . "%", escape: "\\"))
            ->orderBy($column->asc())
            ->limit(10)
            ->fetchAll();
        $names = [];
        foreach($rows as $row){
            $names[] = $row->get($users->name);
        }
        return $names;
    }
    //# end search
}
