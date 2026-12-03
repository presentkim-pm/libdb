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
 * docs/compatibility.md names the versions that CI runs. This keeps the page and its sources (tests/server/run.sh,
 * .github/workflows/ci.yml and composer.lock) from drifting apart, and keeps dates out of the page.
 */
final class CompatibilityDocsTest extends TestCase{
    private string $page = "";

    protected function setUp() : void{
        $this->page = $this->read("docs/compatibility.md");
    }

    public function testThePinsOfRunShAreOnThePage() : void{
        $script = $this->read("tests/server/run.sh");
        foreach(["PHP_TAG" => "LIBDB_PHP_TAG", "SERVER_VERSION" => "LIBDB_SERVER_VERSION", "SCOPER_VERSION" => "LIBDB_SCOPER_VERSION"] as $name => $override){
            self::assertSame(1, preg_match('/^\s+' . $name . '="\$\{' . $override . ':-([^}]+)\}"/m', $script, $match), $name);
            self::assertStringContainsString($match[1], $this->page, "run.sh pins $name to {$match[1]}, the page says otherwise");
        }
    }

    public function testTheMysqlTagsOfTheCiMatrixAreOnThePage() : void{
        $ci = $this->read(".github/workflows/ci.yml");
        self::assertSame(1, preg_match('/^\s+mysql: \[([^\]]+)\]/m', $ci, $match));
        $tags = array_map(static fn(string $tag) : string => trim($tag, " \""), explode(",", $match[1]));
        self::assertNotSame([], $tags);
        foreach($tags as $tag){
            self::assertStringContainsString("mysql:" . $tag, $this->page, "ci.yml runs mysql:$tag, the page does not name it");
        }
    }

    public function testTheLockedToolVersionsAreOnThePage() : void{
        $lock = json_decode($this->read("composer.lock"), true);
        self::assertIsArray($lock);
        $versions = [];
        foreach(["packages", "packages-dev"] as $key){
            $list = $lock[$key] ?? [];
            foreach(is_array($list) ? $list : [] as $package){
                if(is_array($package) && is_string($package["name"] ?? null) && is_string($package["version"] ?? null)){
                    $versions[$package["name"]] = $package["version"];
                }
            }
        }
        foreach(["phpunit/phpunit" => "PHPUnit ", "phpstan/phpstan" => "PHPStan ", "axolotl-pm/pocketmine-mp" => "axolotl-pm/pocketmine-mp **"] as $name => $prefix){
            self::assertArrayHasKey($name, $versions);
            self::assertStringContainsString($prefix . $versions[$name], $this->page, "composer.lock has $name " . $versions[$name]);
        }
    }

    public function testThePageHasNoDates() : void{
        self::assertSame(0, preg_match('/\b20\d\d-\d\d-\d\d\b/', $this->page), "a date on the page will rot");
        self::assertSame(0, preg_match('/\b(January|February|March|April|May|June|July|August|September|October|November|December) 20\d\d\b/', $this->page));
        self::assertSame(0, preg_match('/\btoday\b/i', str_replace("it is not a promise about today", "", $this->page)));
    }

    private function read(string $path) : string{
        $text = file_get_contents(dirname(__DIR__) . "/" . $path);
        self::assertIsString($text, $path);
        return $text;
    }
}
