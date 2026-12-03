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

use kim\present\libdb\Database;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\MysqlSsl;
use kim\present\libdb\SqlException;
use PHPUnit\Framework\TestCase;

/** The TLS settings: which CA files are trusted, and what the driver does with them. Needs no server. */
final class MysqlSslTest extends TestCase{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown() : void{
        foreach($this->files as $file){
            @unlink($file);
        }
    }

    public function testAGivenCaFileIsTheOnlyTrustAnchor() : void{
        $ssl = new MysqlSsl("/etc/my-ca.pem");
        $locations = ["ini_cafile" => $this->file(), "default_cert_file" => $this->file(), "default_cert_dir" => sys_get_temp_dir()];
        self::assertSame(["/etc/my-ca.pem", null], $ssl->trustAnchors($locations));
    }

    public function testWithoutACaTheSystemBundleOfPhpIniComesFirst() : void{
        $ini = $this->file();
        $default = $this->file();
        $anchors = (new MysqlSsl())->trustAnchors([
            "ini_cafile" => $ini,
            "ini_capath" => sys_get_temp_dir(),
            "default_cert_file" => $default,
            "default_cert_dir" => "/does/not/exist"
        ]);
        self::assertSame([$ini, sys_get_temp_dir()], $anchors);
    }

    public function testWithoutACaTheDefaultLocationsOfOpenSslAreUsedWhenTheyExist() : void{
        $default = $this->file();
        $anchors = (new MysqlSsl())->trustAnchors([
            "ini_cafile" => "",
            "ini_capath" => "",
            "default_cert_file" => $default,
            "default_cert_dir" => sys_get_temp_dir()
        ]);
        self::assertSame([$default, sys_get_temp_dir()], $anchors);
    }

    public function testLocationsThatDoNotExistAreLeftOut() : void{
        $anchors = (new MysqlSsl())->trustAnchors([
            "ini_cafile" => "/does/not/exist.pem",
            "default_cert_file" => "/does/not/exist/either.pem",
            "default_cert_dir" => "/does/not/exist"
        ]);
        self::assertSame([null, null], $anchors);
        self::assertSame([null, null], (new MysqlSsl())->trustAnchors([]));
    }

    public function testTheRealLocationsOfThisPhpAreUsable() : void{
        if(!function_exists("openssl_get_cert_locations")){
            self::markTestSkipped("ext-openssl is not available");
        }
        [$file, $dir] = (new MysqlSsl())->trustAnchors();
        self::assertTrue($file === null || is_file($file));
        self::assertTrue($dir === null || is_dir($dir));
    }

    public function testASslSettingIsVerifiedUnlessItSaysOtherwise() : void{
        self::assertTrue((new MysqlSsl())->verify);
        self::assertFalse((new MysqlSsl(verify: false))->verify);
    }

    public function testAMissingCaFileFailsTheConnectionWithAClearMessage() : void{
        if(!extension_loaded("mysqli")){
            self::markTestSkipped("ext-mysqli is not available");
        }
        //the connection is opened when the database is created, before any query
        try{
            Database::createDirect(DatabaseConfig::mysql(
                host: "127.0.0.1",
                username: "u",
                password: "p",
                schema: "s",
                ssl: new MysqlSsl("/does/not/exist/ca.pem")
            ))->close();
            self::fail("expected the connection to fail");
        }catch(SqlException $e){
            self::assertStringContainsString("mysql.ssl.ca is not a readable file", $e->getMessage());
        }
    }

    private function file() : string{
        $file = tempnam(sys_get_temp_dir(), "libdb-ca");
        self::assertNotFalse($file);
        $this->files[] = $file;
        return $file;
    }
}
