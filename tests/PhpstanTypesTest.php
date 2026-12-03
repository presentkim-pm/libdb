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

use PHPUnit\Framework\TestCase;

/**
 * The typed DSL must reject values of the wrong type at analysis time: runs PHPStan on tests/phpstan/negative, which
 * holds one wrong call per line, and expects exactly those lines to be reported.
 */
final class PhpstanTypesTest extends TestCase{
    public function testWrongValueTypesAreRejectedByPhpstan() : void{
        $root = dirname(__DIR__);
        $phpstan = $root . "/vendor/phpstan/phpstan/phpstan";
        if(!is_file($phpstan) || !function_exists("proc_open")){
            self::markTestSkipped("PHPStan is not installed");
        }
        $command = [
            PHP_BINARY, "-d", "memory_limit=2G", $phpstan, "analyse", "--no-progress", "--error-format=json",
            "--configuration=" . $root . "/tests/phpstan/negative.neon",
            "--autoload-file=" . $root . "/vendor/autoload.php"
        ];
        $process = proc_open($command, [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes, $root);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        $lines = [];
        $files = $report["files"] ?? [];
        self::assertIsArray($files);
        foreach($files as $file){
            self::assertIsArray($file);
            $messages = $file["messages"] ?? [];
            self::assertIsArray($messages);
            foreach($messages as $message){
                self::assertIsArray($message);
                $lines[] = $message["line"] ?? 0;
            }
        }
        sort($lines);
        //one error for each wrong call, none for the fine ones
        self::assertSame([13, 14, 15, 15, 16], $lines, $output);
    }
}
