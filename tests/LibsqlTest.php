<?php

declare(strict_types=1);

namespace kim\present\libsql\tests;

use kim\present\libsql\Libsql;
use PHPUnit\Framework\TestCase;
use pocketmine\VersionInfo;

final class LibsqlTest extends TestCase{
    public function testGreet() : void{
        self::assertSame("Hello, Steve!", Libsql::greet("Steve"));
    }

    public function testServerDependencyIsAutoloaded() : void{
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', VersionInfo::BASE_VERSION);
    }
}
