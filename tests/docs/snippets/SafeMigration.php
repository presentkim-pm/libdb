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
use kim\present\libdb\Transaction;

/** The migration step that is safe to run twice, in docs/schema.md ("Steps that can run twice"). The page shows the marked region, as it is. */
final class SafeMigration{
    //# begin addColumn
    /**
     * A step that adds a column only when it is missing. On MySQL `ALTER TABLE` commits at once, so a step that
     * crashed after it (or lost the connection before its version was recorded) runs again at the next start.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    public static function addWorldColumn(Transaction $tx) : Generator{
        $found = yield from $tx->raw([
            "sqlite" => "SELECT 1 FROM pragma_table_info('homes') WHERE name = 'world'",
            "mysql" => "SELECT 1 FROM information_schema.COLUMNS "
                . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homes' AND COLUMN_NAME = 'world'"
        ])->fetchAll();
        if($found === []){
            yield from $tx->raw("ALTER TABLE homes ADD COLUMN world VARCHAR(64) NOT NULL DEFAULT 'world'")->run();
        }
    }
    //# end addColumn
}
