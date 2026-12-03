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

namespace libdbtest;

/** The checks and the numbers of one run, written as JSON at the end. */
final class Report{
    /** @var array<string, array{ok: bool, detail: string}> */
    private array $checks = [];
    /** @var array<string, float|int|string> */
    private array $numbers = [];

    public function check(string $name, bool $ok, string $detail = "") : void{
        $this->checks[$name] = ["ok" => $ok, "detail" => $detail];
    }

    public function number(string $name, float|int|string $value) : void{
        $this->numbers[$name] = is_float($value) ? round($value, 3) : $value;
    }

    public function failed() : int{
        return count(array_filter($this->checks, static fn(array $c) : bool => !$c["ok"]));
    }

    /** @param list<float> $samples */
    public static function median(array $samples) : float{
        sort($samples);
        $n = count($samples);
        return $n === 0 ? 0.0 : ($n % 2 === 1 ? $samples[intdiv($n, 2)] : ($samples[$n / 2 - 1] + $samples[$n / 2]) / 2);
    }

    /** @param list<float> $samples */
    public static function percentile(array $samples, float $p) : float{
        sort($samples);
        return $samples === [] ? 0.0 : $samples[(int) min(count($samples) - 1, floor(count($samples) * $p))];
    }

    /** Whether the code of this run is cached by opcache, and whether the JIT is on. */
    private static function opcache() : string{
        if(!function_exists("opcache_get_status")){
            return "opcache not loaded";
        }
        $status = @opcache_get_status(false);
        if(!is_array($status) || ($status["opcache_enabled"] ?? false) !== true){
            return "opcache loaded but off";
        }
        $jit = $status["jit"] ?? null;
        $jitOn = is_array($jit) && ($jit["on"] ?? false) === true;
        return "opcache on, JIT " . ($jitOn ? "on" : "off");
    }

    public function toJson() : string{
        $passed = count($this->checks) - $this->failed();
        return json_encode([
            "passed" => $passed,
            "failed" => $this->failed(),
            "checks" => $this->checks,
            "numbers" => $this->numbers,
            "php" => PHP_VERSION,
            "server" => \pocketmine\VersionInfo::NAME . " " . \pocketmine\VersionInfo::BASE_VERSION,
            "pmmpthread" => (string) phpversion("pmmpthread"),
            "sqlite" => \SQLite3::version()["versionString"],
            "opcache" => self::opcache(),
            "ts" => date("c")
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
