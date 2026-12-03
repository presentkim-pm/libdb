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
 * .github/workflows/ci.yml) from drifting apart, and keeps dates out of the page. It also checks that no link of the
 * README, the CHANGELOG, SECURITY.md or a page of docs/ points to a file or a heading that does not exist.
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

    public function testTheMariadbTagsOfTheCiMatrixAreOnThePage() : void{
        $ci = $this->read(".github/workflows/ci.yml");
        self::assertSame(1, preg_match('/^\s+mariadb: \[([^\]]+)\]/m', $ci, $match));
        $tags = array_map(static fn(string $tag) : string => trim($tag, " \""), explode(",", $match[1]));
        self::assertNotSame([], $tags);
        foreach($tags as $tag){
            self::assertStringContainsString("mariadb:" . $tag, $this->page, "ci.yml runs mariadb:$tag, the page does not name it");
        }
    }

    public function testThePageHasNoDates() : void{
        self::assertSame(0, preg_match('/\b20\d\d-\d\d-\d\d\b/', $this->page), "a date on the page will rot");
        self::assertSame(0, preg_match('/\b(January|February|March|April|May|June|July|August|September|October|November|December) 20\d\d\b/', $this->page));
        self::assertSame(0, preg_match('/\btoday\b/i', str_replace("it is not a promise about today", "", $this->page)));
    }

    /** Joins a relative link to the directory of the page, resolving `.` and `..`. */
    private static function resolve(string $directory, string $path) : string{
        $parts = $directory === "." ? [] : explode("/", $directory);
        foreach(explode("/", $path) as $part){
            if($part === ".." ){
                array_pop($parts);
            }elseif($part !== "." && $part !== ""){
                $parts[] = $part;
            }
        }
        return implode("/", $parts);
    }

    /** @return list<string> every markdown file whose links are checked, relative to the repository */
    private function markdownFiles() : array{
        $files = ["README.md", "CHANGELOG.md", "SECURITY.md"];
        $pages = glob(dirname(__DIR__) . "/docs/*.md");
        self::assertNotFalse($pages);
        foreach($pages as $path){
            $files[] = "docs/" . basename($path);
        }
        return $files;
    }

    /**
     * The GitHub ids of the headings of a page, with `-1`, `-2` for repeated ones. Code blocks are skipped.
     *
     * @return list<string>
     */
    private function anchorsOf(string $text) : array{
        $anchors = [];
        $seen = [];
        $inCode = false;
        $lines = preg_split("/\R/", $text);
        self::assertNotFalse($lines);
        foreach($lines as $line){
            if(preg_match('/^\s*(```|~~~)/', $line) === 1){
                $inCode = !$inCode;
                continue;
            }
            if($inCode){
                continue;
            }
            if(preg_match('/^#{1,6}\s+(.+?)\s*#*\s*$/', $line, $match) === 1){
                $title = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $match[1]) ?? $match[1];
                $slug = strtolower(str_replace("`", "", $title));
                $slug = preg_replace('/[^\p{L}\p{N}_\- ]/u', "", $slug) ?? $slug;
                $slug = str_replace(" ", "-", $slug);
                $count = $seen[$slug] ?? 0;
                $seen[$slug] = $count + 1;
                $anchors[$count === 0 ? $slug : $slug . "-" . $count] = true;
            }
            if(preg_match_all('/<a\s+(?:name|id)="([^"]+)"/', $line, $names) > 0){
                foreach($names[1] as $name){
                    $anchors[$name] = true;
                }
            }
        }
        return array_keys($anchors);
    }

    public function testNoInternalLinkPointsToAMissingFileOrHeading() : void{
        $root = dirname(__DIR__);
        $anchors = [];
        $broken = [];
        foreach($this->markdownFiles() as $file){
            $text = $this->read($file);
            // links in code blocks and inline code are examples, not links
            $stripped = preg_replace('/```.*?```/s', "", $text) ?? $text;
            $stripped = preg_replace('/`[^`\n]*`/', "", $stripped) ?? $stripped;
            preg_match_all('/\]\(([^)\s]+)\)|^\[[^\]]+\]:\s*(\S+)/m', $stripped, $matches, PREG_SET_ORDER);
            foreach($matches as $match){
                $target = ($match[1] ?? "") !== "" ? $match[1] : ($match[2] ?? "");
                if($target === "" || preg_match('~^([a-z][a-z0-9+.\-]*:|//)~i', $target) === 1){
                    continue;
                }
                [$path, $fragment] = array_pad(explode("#", $target, 2), 2, "");
                $targetFile = $path === "" ? $file : self::resolve(dirname($file), $path);
                if(!is_file($root . "/" . $targetFile)){
                    $broken[] = $file . ": " . $target . " (no file " . $targetFile . ")";
                    continue;
                }
                if($fragment === "" || !str_ends_with($targetFile, ".md")){
                    continue;
                }
                $anchors[$targetFile] ??= $this->anchorsOf($this->read($targetFile));
                if(!in_array(strtolower($fragment), $anchors[$targetFile], true)){
                    $broken[] = $file . ": " . $target . " (no heading #" . $fragment . " in " . $targetFile . ")";
                }
            }
        }
        self::assertSame([], $broken, "dead internal links");
    }

    public function testTheAnchorCheckSeesAMissingHeading() : void{
        $anchors = $this->anchorsOf("# Title\n\n## 5. Build it and run it\n\n```\n## not a heading\n```\n\n## Same\n\n## Same\n\n### `code` and *bold*\n");
        self::assertContains("5-build-it-and-run-it", $anchors);
        self::assertContains("same-1", $anchors);
        self::assertContains("code-and-bold", $anchors);
        self::assertNotContains("not-a-heading", $anchors);
        self::assertNotContains("6-run-it-on-a-server", $anchors);
    }

    private function read(string $path) : string{
        $text = file_get_contents(dirname(__DIR__) . "/" . $path);
        self::assertIsString($text, $path);
        return $text;
    }
}
