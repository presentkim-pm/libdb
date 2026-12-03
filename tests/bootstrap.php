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

/*
 * PocketMine-MP's CoreConstants.php (loaded by the Composer autoloader, which PHPUnit includes before this file)
 * expects its data packages under its own vendor/ directory, as when the server is the root project.
 * Installed as a dev dependency they live in our vendor/, so point the server's vendor/ there.
 */
$vendor = dirname(__DIR__) . '/vendor';
$serverVendor = $vendor . '/axolotl-pm/pocketmine-mp/vendor';
if(!file_exists($serverVendor) && !@symlink('../..', $serverVendor) && !is_dir($serverVendor)){
    throw new \RuntimeException("Could not link $serverVendor to $vendor");
}

require_once $vendor . '/autoload.php';

/*
 * Polyfills for the server's native extensions (ext-encoding, ext-morton, ...) can be required here
 * when your tests touch item or block code, e.g.:
 *
 *     if(!extension_loaded('encoding')){
 *         require __DIR__ . '/polyfill/encoding.php';
 *     }
 *
 * See tests/polyfill in https://github.com/presentkim-pm/item-serialize-utils for an example.
 */
