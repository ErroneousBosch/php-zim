<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\ZimTools;
use PHPUnit\Framework\TestCase;

final class ZimToolsTest extends TestCase
{
    public function testAvailableFindsExecutablesOnPath(): void
    {
        self::assertTrue(ZimTools::available('php'));
        self::assertFalse(ZimTools::available('php-zim-no-such-tool'));
        // names are looked up, never interpreted by a shell
        self::assertFalse(ZimTools::available('php; true'));
    }

    public function testParsesVersionOutput(): void
    {
        // zim-tools 3.2.0 locally (multi-line) and 3.5.0 as CI's notice showed it
        self::assertSame(
            ['tool' => '3.2.0', 'libzim' => '8.2.1'],
            ZimTools::parseVersions("zim-tools 3.2.0\n\nlibzim 8.2.1\n+ libzstd 1.5.5\n+ liblzma 5.4.5\n"),
        );
        self::assertSame(
            ['tool' => '3.5.0', 'libzim' => '9.2.3'],
            ZimTools::parseVersions('zim-tools 3.5.0 libzim 9.2.3 + libzstd 1.5.7 + liblzma 5.8.1'),
        );
        self::assertSame(['tool' => null, 'libzim' => null], ZimTools::parseVersions('garbage'));
    }

    public function testInstalledVersionsAreDetected(): void
    {
        if (!ZimTools::available('zimcheck')) {
            self::markTestSkipped('zimcheck not installed');
        }
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) ZimTools::version('zimcheck'));
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) ZimTools::libzimVersion('zimcheck'));
        self::assertNull(ZimTools::version('php-zim-no-such-tool'));
    }
}
