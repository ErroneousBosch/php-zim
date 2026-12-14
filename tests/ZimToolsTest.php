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
}
