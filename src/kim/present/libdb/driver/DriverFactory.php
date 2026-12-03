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

namespace kim\present\libdb\driver;

use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\DialectType;
use kim\present\libdb\SqlException;

/**
 * Opens the driver that matches a config.
 *
 * @internal
 */
final class DriverFactory{
    private function __construct(){}

    /**
     * @throws SqlException if the connection cannot be established
     */
    public static function create(DatabaseConfig $config) : Driver{
        return match($config->type){
            DialectType::SQLITE => new SqliteDriver($config->file),
            DialectType::MYSQL => new MysqlDriver($config)
        };
    }
}
