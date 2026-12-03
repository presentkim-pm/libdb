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

namespace kim\present\libdb\thread;

/**
 * Finds the Composer autoloader that loads libdb, so that a worker thread can load it too. A worker thread starts with
 * the server's class loader only, which knows the `src/` of the plugins but not their `vendor/` folder: without this the
 * thread dies with `Class "kim\present\libdb\thread\JobCodec" not found` as soon as a plugin ships libdb in `vendor/`.
 *
 * @internal
 */
final class AutoloaderLocator{
    private function __construct(){}

    /**
     * Returns the `vendor/autoload.php` of the Composer autoloader that loads the class, or null when no Composer
     * autoloader does (libdb is part of the plugin's `src/`, or the server loads it): the thread then finds it
     * through the server's class loader.
     *
     * @param class-string $class
     */
    public static function locate(string $class) : ?string{
        // Composer declares its ClassLoader class once per process (the server's), and every autoloader of a plugin is
        // an object of it, so the class says nothing about the plugin: ClassLoader::getRegisteredLoaders() lists the
        // autoloaders by vendor folder. It is called through the class name of a registered loader and not named here,
        // because a plugin that shades its libraries (php-scoper) gets every class name in this file rewritten.
        foreach(spl_autoload_functions() as $function){
            if(!is_array($function) || !is_object($function[0]) || !method_exists($function[0], "findFile")){
                continue;
            }
            $list = $function[0]::class . "::getRegisteredLoaders";
            $registered = is_callable($list) ? $list() : null;
            if(!is_array($registered)){
                continue;
            }
            foreach($registered as $vendorDir => $loader){
                $autoload = $vendorDir . "/autoload.php";
                if(is_object($loader) && method_exists($loader, "findFile") && $loader->findFile($class) !== false && is_file($autoload)){
                    return $autoload;
                }
            }
            return null;
        }
        return null;
    }
}
