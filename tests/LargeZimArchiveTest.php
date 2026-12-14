<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\ZimArchive;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Real-world, multi-GB archive (DIY StackExchange, ~2 GB, 519k entries,
 * 2617 clusters). Its dirents are not stored in pointer order, so it guards
 * against layout assumptions. Skipped when the file is absent; run alone
 * with `phpunit --group large-archive`.
 */
#[Group('large-archive')]
final class LargeZimArchiveTest extends TestCase
{
    private const ZIM = __DIR__ . '/../openZIM_diy.stackexchange.com_en_all_.zim';

    private static ?ZimArchive $zim = null;

    private static function zim(): ZimArchive
    {
        return self::$zim ?? throw new \LogicException('setUpBeforeClass did not load the archive');
    }

    public static function setUpBeforeClass(): void
    {
        if (!is_file(self::ZIM)) {
            self::markTestSkipped('Large sample ZIM file not present');
        }
        self::$zim = ZimArchive::open(self::ZIM);
    }

    public function testHeader(): void
    {
        $h = self::zim()->getHeader();
        self::assertSame(519277, $h['articleCount']);
        self::assertSame(2617, $h['clusterCount']);
        self::assertSame(519277, self::zim()->getEntryCount());
    }

    public function testEveryEntryParsesWithTitle(): void
    {
        $count = 0;
        $namespaces = [];
        foreach (self::zim()->entries() as $entry) {
            $count++;
            $namespaces[$entry->namespace] = true;
            // empty titles fall back to the path; only the root redirect C/"" has neither
            if ($entry->title === '' && $entry->path !== '') {
                self::fail("Entry {$entry->index} has an empty title");
            }
        }
        self::assertSame(519277, $count);
        self::assertArrayHasKey('C', $namespaces);
    }

    public function testMainEntryContent(): void
    {
        $main = self::zim()->getMainEntry();
        self::assertNotNull($main);
        $html = self::zim()->getContent($main->index);
        self::assertStringContainsString('<', $html);
    }

    public function testFirstAndLastClusterBlobs(): void
    {
        // the lowest and highest cluster numbers cover both ends of the cluster area
        $byCluster = [];
        foreach (self::zim()->entries() as $entry) {
            if ($entry->clusterNum !== null && $entry->blobNum !== null) {
                $byCluster[$entry->clusterNum] ??= $entry;
            }
        }
        $clusters = array_keys($byCluster);
        if ($clusters === []) {
            self::fail('No content entries found');
        }
        foreach ([min($clusters), max($clusters)] as $n) {
            self::assertNotSame('', self::zim()->getContent($byCluster[$n]->index, false), "cluster $n");
        }
    }
}
