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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * TLS against a real server whose certificate is signed by a private CA and valid for LIBDB_MYSQL_HOST (CI creates
 * both, see .github/workflows/ci.yml). It runs only when LIBDB_MYSQL_TLS_CA names the CA file of that server;
 * LIBDB_MYSQL_TLS_OTHER_CA names the file of a second, unrelated CA.
 */
#[Group("mysql-tls")]
final class MysqlTlsTest extends TestCase{
    private string $ca = "";

    protected function setUp() : void{
        $ca = getenv("LIBDB_MYSQL_TLS_CA");
        if($ca === false || $ca === ""){
            self::markTestSkipped("LIBDB_MYSQL_TLS_CA is not set");
        }
        if(!extension_loaded("mysqli")){
            self::markTestSkipped("ext-mysqli is not available");
        }
        $this->ca = $ca;
    }

    public function testTheRightCaConnectsAndTheConnectionIsEncrypted() : void{
        self::assertNotSame("", $this->cipher(new MysqlSsl($this->ca)));
    }

    public function testAVerifiedConnectionWithoutTheCaIsRefusedBecauseTheSystemDoesNotTrustThePrivateCa() : void{
        $this->expectException(SqlException::class);
        $this->cipher(new MysqlSsl());
    }

    public function testAnUnrelatedCaIsRefused() : void{
        $other = getenv("LIBDB_MYSQL_TLS_OTHER_CA");
        if($other === false || $other === ""){
            self::markTestSkipped("LIBDB_MYSQL_TLS_OTHER_CA is not set");
        }
        $this->expectException(SqlException::class);
        $this->cipher(new MysqlSsl($other));
    }

    public function testVerifyFalseStillEncryptsButTrustsAnyCertificate() : void{
        self::assertNotSame("", $this->cipher(new MysqlSsl(verify: false)));
    }

    /** Opens a connection with the setting and returns the cipher of the session ("" when it is not encrypted). */
    private function cipher(MysqlSsl $ssl) : string{
        $db = Database::createDirect(DatabaseConfig::mysql(
            host: self::env("LIBDB_MYSQL_HOST", "127.0.0.1"),
            username: self::env("LIBDB_MYSQL_USER", "root"),
            password: self::env("LIBDB_MYSQL_PASSWORD", ""),
            schema: self::env("LIBDB_MYSQL_SCHEMA", "libdb_test"),
            port: (int) self::env("LIBDB_MYSQL_PORT", "3306"),
            ssl: $ssl
        ));
        try{
            $row = GeneratorRunner::await($db->raw("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchOne());
            self::assertIsArray($row);
            $value = array_values($row)[1] ?? "";
            return is_string($value) ? $value : "";
        }finally{
            $db->close();
        }
    }

    private static function env(string $name, string $default) : string{
        $value = getenv($name);
        return $value === false || $value === "" ? $default : $value;
    }
}
