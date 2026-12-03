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

namespace kim\present\libdb\migration;

use Closure;
use Generator;
use InvalidArgumentException;
use kim\present\libdb\Database;
use kim\present\libdb\DialectType;
use kim\present\libdb\Transaction;

/**
 * Applies versioned steps once and records them in a bookkeeping table. See {@link Database::migrate()}.
 *
 * @internal
 */
final class Migrator{
    private const string TABLE = "libdb_migrations";
    private const int MAX_NAME_LENGTH = 64;

    private function __construct(){}

    /**
     * @param array<int, Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>> $steps version => step
     *
     * @return Generator<mixed, mixed, mixed, int> the highest applied version, 0 if there is none
     * @throws InvalidArgumentException if the name is empty or longer than 64 characters, or a version is lower than 1
     */
    public static function migrate(Database $db, string $name, array $steps) : Generator{
        if($name === ""){
            throw new InvalidArgumentException("Migration name must not be empty");
        }
        //the column is VARCHAR(64), which MySQL counts in characters; SQLite would accept any length
        $length = preg_match_all('/./su', $name);
        if(($length === false ? strlen($name) : $length) > self::MAX_NAME_LENGTH){
            throw new InvalidArgumentException(
                "Migration name \"$name\" is longer than " . self::MAX_NAME_LENGTH . " characters"
            );
        }
        foreach($steps as $version => $_){
            if($version < 1){
                throw new InvalidArgumentException("Migration versions start at 1, got $version");
            }
        }
        ksort($steps);

        yield from $db->raw(self::createTableSql($db))->run();

        $table = $db->getDialect()->quoteIdentifier(self::TABLE);
        $rows = yield from $db->raw("SELECT version FROM $table WHERE name = ?", [$name])->fetchAll();
        $applied = [];
        foreach($rows as $row){
            $applied[(int) $row["version"]] = true;
        }

        foreach($steps as $version => $step){
            if(isset($applied[$version])){
                continue;
            }
            yield from $db->transaction(function(Transaction $transaction) use ($table, $name, $version, $step) : Generator{
                yield from $step($transaction);
                yield from $transaction->raw(
                    "INSERT INTO $table (name, version, applied_at) VALUES (?, ?, ?)",
                    [$name, $version, time()]
                )->execute();
            });
            $applied[$version] = true;
        }
        return count($applied) === 0 ? 0 : max(array_keys($applied));
    }

    private static function createTableSql(Database $db) : string{
        $dialect = $db->getDialect();
        $table = $dialect->quoteIdentifier(self::TABLE);
        $name = $dialect->quoteIdentifier("name");
        $version = $dialect->quoteIdentifier("version");
        $appliedAt = $dialect->quoteIdentifier("applied_at");
        $integer = $dialect->getType() === DialectType::SQLITE ? "INTEGER" : "INT";
        $bigInteger = $dialect->getType() === DialectType::SQLITE ? "INTEGER" : "BIGINT";
        $options = $dialect->getType() === DialectType::SQLITE ? "" : " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        return "CREATE TABLE IF NOT EXISTS $table ($name VARCHAR(" . self::MAX_NAME_LENGTH . ") NOT NULL, $version $integer NOT NULL, "
            . "$appliedAt $bigInteger NOT NULL, PRIMARY KEY ($name, $version))$options";
    }
}
