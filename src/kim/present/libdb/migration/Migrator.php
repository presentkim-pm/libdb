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
use kim\present\libdb\CompiledQuery;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\DialectType;
use kim\present\libdb\MigrationLockException;
use kim\present\libdb\PinnedConnection;
use kim\present\libdb\QueryMode;
use kim\present\libdb\QueryResult;
use kim\present\libdb\Transaction;

/**
 * Applies versioned steps once and records them in a bookkeeping table. See {@link Database::migrate()}.
 *
 * @internal
 */
final class Migrator{
    private const string TABLE = "libdb_migrations";
    private const int MAX_NAME_LENGTH = 64;
    /** Seconds that migrate() waits for the MySQL lock unless the caller says otherwise. */
    public const int DEFAULT_LOCK_TIMEOUT = 30;
    private const string LOCK_PREFIX = "libdb_migrate_";
    /** MySQL limits the name of a lock to 64 characters. */
    private const int MAX_LOCK_NAME_LENGTH = 64;

    private function __construct(){}

    /**
     * @param array<int, Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>> $steps version => step
     * @param int|null $lockTimeout seconds to wait for the MySQL lock; null for no lock
     *
     * @return Generator<mixed, mixed, mixed, int> the highest applied version, 0 if there is none
     * @throws InvalidArgumentException if the name is empty or longer than 64 characters, a version is lower than 1, or
     *                                  the lock timeout is negative
     * @throws MigrationLockException   on MySQL, if the lock is not free within the timeout, or is lost
     */
    public static function migrate(Database $db, string $name, array $steps, ?int $lockTimeout = self::DEFAULT_LOCK_TIMEOUT) : Generator{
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
        if($lockTimeout !== null && $lockTimeout < 0){
            throw new InvalidArgumentException("The lock timeout must not be negative, got $lockTimeout");
        }
        ksort($steps);

        yield from $db->raw(self::createTableSql($db))->run();

        if($lockTimeout === null || $db->getDialect()->getType() !== DialectType::MYSQL){
            //SQLite: every step starts with BEGIN IMMEDIATE, which takes the write lock of the file, and looks again
            //whether the step was applied while it waited
            return yield from self::apply(
                $db->getDialect(),
                $name,
                $steps,
                $db->run(...),
                $db->transaction(...),
                null
            );
        }
        return yield from $db->pinned(function(PinnedConnection $connection) use ($db, $name, $steps, $lockTimeout) : Generator{
            $lock = yield from self::lockName($connection, $name);
            yield from self::acquire($connection, $lock, $lockTimeout);
            try{
                return yield from self::apply(
                    $db->getDialect(),
                    $name,
                    $steps,
                    $connection->run(...),
                    $connection->transaction(...),
                    $lock
                );
            }finally{
                try{
                    yield from $connection->run(new CompiledQuery("SELECT RELEASE_LOCK(?)", [$lock], QueryMode::SELECT));
                }catch(DatabaseException){
                    //a lost connection released it already, and the result of the migration is what matters
                }
            }
        });
    }

    /**
     * Applies the steps that are not recorded yet.
     *
     * @param array<int, Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>>          $steps       by version, ascending
     * @param Closure(CompiledQuery) : Generator<mixed, mixed, mixed, QueryResult>                $run         runs a statement
     * @param Closure(Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>) : Generator<mixed, mixed, mixed, mixed> $transaction runs a transaction
     * @param string|null                                                                           $lock        the MySQL lock that must still be held before each step
     *
     * @return Generator<mixed, mixed, mixed, int> the highest applied version
     */
    private static function apply(Dialect $dialect, string $name, array $steps, Closure $run, Closure $transaction, ?string $lock) : Generator{
        $table = $dialect->quoteIdentifier(self::TABLE);
        $result = yield from $run(new CompiledQuery("SELECT version FROM $table WHERE name = ?", [$name], QueryMode::SELECT));
        $applied = [];
        foreach($result->rows as $row){
            $applied[(int) $row["version"]] = true;
        }

        foreach($steps as $version => $step){
            if(isset($applied[$version])){
                continue;
            }
            if($lock !== null){
                yield from self::assertHeld($run, $lock);
            }
            yield from $transaction(function(Transaction $transaction) use ($table, $name, $version, $step) : Generator{
                //another server may have applied the step while this one waited for its turn
                $done = yield from $transaction->raw("SELECT 1 FROM $table WHERE name = ? AND version = ?", [$name, $version])->fetchAll();
                if($done !== []){
                    return;
                }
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

    /**
     * The name of the lock: `libdb_migrate_<schema>_<name>`, or `libdb_migrate_` and 40 hex characters of a hash when
     * that is longer than the 64 characters that MySQL allows. The same on every server that uses the schema and name.
     *
     * @param PinnedConnection $connection
     *
     * @return Generator<mixed, mixed, mixed, string>
     */
    private static function lockName(PinnedConnection $connection, string $name) : Generator{
        $result = yield from $connection->run(new CompiledQuery("SELECT DATABASE() AS d", [], QueryMode::SELECT));
        $schema = $result->rows[0]["d"] ?? "";
        $schema = is_string($schema) ? $schema : "";
        $plain = self::LOCK_PREFIX . $schema . "_" . $name;
        return strlen($plain) <= self::MAX_LOCK_NAME_LENGTH
            ? $plain
            : self::LOCK_PREFIX . substr(sha1($schema . "\0" . $name), 0, 40);
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws MigrationLockException if another connection holds the lock for longer than the timeout
     */
    private static function acquire(PinnedConnection $connection, string $lock, int $timeout) : Generator{
        $result = yield from $connection->run(new CompiledQuery("SELECT GET_LOCK(?, ?) AS l", [$lock, $timeout], QueryMode::SELECT));
        $got = $result->rows[0]["l"] ?? null;
        if(!(is_int($got) || is_string($got)) || (int) $got !== 1){
            throw MigrationLockException::timedOut($lock, $timeout);
        }
    }

    /**
     * Checks that this connection still holds the lock: a dropped and reopened connection has lost it without a word.
     *
     * @param Closure(CompiledQuery) : Generator<mixed, mixed, mixed, QueryResult> $run
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws MigrationLockException
     */
    private static function assertHeld(Closure $run, string $lock) : Generator{
        $result = yield from $run(new CompiledQuery("SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS h", [$lock], QueryMode::SELECT));
        $held = $result->rows[0]["h"] ?? null;
        if(!(is_int($held) || is_string($held)) || (int) $held !== 1){
            throw MigrationLockException::lost($lock);
        }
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
        //the server default of MySQL 8 (utf8mb4_0900_ai_ci) ignores case and accents, so "Homes" and "homes" would be
        //one migration. Pin the same case-sensitive behaviour as every other text column of libdb (SQLite is BINARY)
        $collation = $dialect->getType() === DialectType::SQLITE ? "" : " COLLATE utf8mb4_bin";
        return "CREATE TABLE IF NOT EXISTS $table ($name VARCHAR(" . self::MAX_NAME_LENGTH . ")$collation NOT NULL, $version $integer NOT NULL, "
            . "$appliedAt $bigInteger NOT NULL, PRIMARY KEY ($name, $version))$options";
    }
}
