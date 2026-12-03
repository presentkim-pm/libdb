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

namespace kim\present\libdb\tests;

use kim\present\libdb\thread\AutoloaderLocator;
use kim\present\libdb\thread\SqlWorker;
use PHPUnit\Framework\TestCase;

final class SqlWorkerAutoloaderTest extends TestCase{
    /**
     * A worker thread only has the server's class loader. libdb in a plugin's vendor/ is found by the Composer
     * autoloader of the plugin, so the worker must be told which file to load (found on a real server, see tests/server).
     */
    public function testTheComposerAutoloaderThatLoadsLibdbIsFound() : void{
        $found = AutoloaderLocator::locate(SqlWorker::class);
        self::assertNotNull($found);
        self::assertSame(realpath(__DIR__ . "/../vendor/autoload.php"), realpath($found));
    }
}
