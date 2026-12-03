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

namespace kim\present\libdb;

/**
 * Thrown by {@link Database::migrate()} on MySQL when it cannot get the lock that keeps two servers from applying the
 * same steps at once, or when it loses the lock (its connection dropped) between two steps. No step was started after
 * that point; the steps that were applied before stay applied and are remembered, so calling `migrate()` again continues.
 * The error is not transient on its own: another server holds the lock for as long as its migration runs.
 */
final class MigrationLockException extends DatabaseException{
    private function __construct(private readonly string $lockName, string $message, ?\Throwable $previous = null){
        parent::__construct($message, $previous);
    }

    /**
     * @internal created by {@link Database::migrate()}
     */
    public static function timedOut(string $lockName, int $seconds) : self{
        return new self(
            $lockName,
            "Could not get the migration lock \"" . $lockName . "\" within " . $seconds . " seconds: another server is "
            . "applying migrations to this database. Start this server again when it is done, or pass a longer "
            . "\$lockTimeout to migrate()"
        );
    }

    /**
     * @internal created by {@link Database::migrate()}
     */
    public static function lost(string $lockName) : self{
        return new self(
            $lockName,
            "The migration lock \"" . $lockName . "\" was lost, probably because the connection to the database dropped. "
            . "No further step was run; start the migration again"
        );
    }

    /** Returns the name of the MySQL lock (`GET_LOCK`) that migrate() waited for or lost. */
    public function getLockName() : string{
        return $this->lockName;
    }
}
