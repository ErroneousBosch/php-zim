<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\ZimArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Real format-5.0 archives: old namespaces (A, I, -, M, X), xz (codec 4)
 * clusters, a header title index, and dirents stored before the clusters.
 * Not committed; each test skips when its file is absent. Fetch with:
 *
 *   curl -LO https://download.kiwix.org/zim/other/installgentoo_en_all_nopic_2019-09.zim
 *     sha256 c5b247c1701272df19ec4080c21cb7681dd19dd755004142ae9be77cc109ee8e
 *   curl -LO https://download.kiwix.org/zim/other/installgentoo_en_all_maxi_2019-09.zim
 *     sha256 e1e38012d4ce2fd39193768d362822117d3987c4df92a101eaba218959262f3a
 *
 * ZimLayoutTest::testExtractMatchesZimdumpOutput() also compares their
 * extraction with zimdump.
 */
final class OldFormatZimArchiveTest extends TestCase
{
    /** @return array<string, array{string, int, int, array<string, int>}> file => [path, entries, clusters, namespaces] */
    public static function archives(): array
    {
        return [
            'nopic' => [__DIR__ . '/../installgentoo_en_all_nopic_2019-09.zim', 614, 4, ['-' => 39, 'A' => 562, 'M' => 11, 'X' => 2]],
            'maxi' => [__DIR__ . '/../installgentoo_en_all_maxi_2019-09.zim', 1251, 8, ['-' => 39, 'A' => 562, 'I' => 637, 'M' => 11, 'X' => 2]],
        ];
    }

    /** @param array<string, int> $namespaces */
    #[DataProvider('archives')]
    public function testReadsOldFormatArchive(string $file, int $entries, int $clusters, array $namespaces): void
    {
        if (!is_file($file)) {
            self::markTestSkipped(basename($file) . ' not present');
        }
        $zim = ZimArchive::open($file);
        $h = $zim->getHeader();
        self::assertSame([5, 0], [$h['major'], $h['minor']]);
        self::assertFalse($zim->usesNewNamespaceScheme());
        self::assertSame($entries, $zim->getEntryCount());
        self::assertSame($clusters, $h['clusterCount']);
        // this layout stores dirents and pointer lists before the clusters
        self::assertLessThan($h['clusterPtrPos'], $h['dirPtrPos']);

        $seen = [];
        foreach ($zim->entries() as $entry) {
            $seen[$entry->namespace] = ($seen[$entry->namespace] ?? 0) + 1;
        }
        ksort($seen);
        self::assertSame($namespaces, $seen);

        $main = $zim->getMainEntry();
        self::assertNotNull($main);
        self::assertSame(['A', 'Main_Page'], [$main->namespace, $main->path]);
        // Main_Page lives in an xz (codec 4) cluster
        self::assertStringContainsString('<', $zim->getContent($main->index));
        self::assertSame($main->index, $zim->findEntry('Main_Page', 'A')?->index);

        $meta = $zim->getMetadata();
        self::assertCount($namespaces['M'], $meta);
        self::assertSame('installgentoo_en_all', $meta['Name']);
        self::assertSame('InstallGentoo Wiki', $meta['Title']);
        self::assertSame('2019-09-18', $meta['Date']);

        $cyber = $zim->findEntry('/cyber/', 'A');
        self::assertNotNull($cyber);
        self::assertSame('https://wiki.installgentoo.com/wiki/%2Fcyber%2F', $zim->getSourceUrl($cyber->index));

        // format 5 uses the A namespace and has no front-article listing
        $articles = array_keys(iterator_to_array($zim->articles()));
        self::assertCount(406, $articles);
        self::assertSame($articles, array_keys(iterator_to_array($zim->articles(frontOnly: true))));
        self::assertSame('A', $zim->getEntry($articles[0])->namespace);
        self::assertCount(406, iterator_to_array($zim->articles(contentOnly: true)));
        $browsers = $zim->findEntry('Web_browsers', 'A');
        self::assertNotNull($browsers);
        self::assertSame(['4chanX', '4chan X', 'Browsers', 'Internet Explorer', 'Web browser'], $zim->getAliases($browsers->index));

        $checks = array_column($zim->validate(true), null, 'check');
        foreach ($checks as $check) {
            if (!str_starts_with($check['check'], 'zimcheck')) {
                self::assertTrue($check['ok'] || $check['level'] !== 'error', "{$check['check']}: {$check['message']}");
            }
        }
        // the header title index is a bare u32 list of articleCount entries
        self::assertSame("Title index: $entries entries", $checks['title-index']['message']);
    }

    public function testDiffBetweenFlavours(): void
    {
        $maxiFile = __DIR__ . '/../installgentoo_en_all_maxi_2019-09.zim';
        $nopicFile = __DIR__ . '/../installgentoo_en_all_nopic_2019-09.zim';
        if (!is_file($maxiFile) || !is_file($nopicFile)) {
            self::markTestSkipped('installgentoo archives not present');
        }
        $maxi = ZimArchive::open($maxiFile);
        $nopic = ZimArchive::open($nopicFile);
        self::assertSame('installgentoo_en_all/_maxi', $maxi->getArchiveKey());
        self::assertSame('installgentoo_en_all/_nopic', $nopic->getArchiveKey());

        // same articles; image markup differs in 183 of them
        $changes = iterator_to_array($maxi->diff($nopic), false);
        self::assertCount(183, $changes);
        $paths = [];
        foreach ($changes as $change) {
            self::assertSame('changed', $change['change']);
            self::assertSame($change['path'], $maxi->getEntry((int) $change['index'])->path);
            self::assertSame($change['path'], $nopic->getEntry((int) $change['oldIndex'])->path);
            self::assertNotSame($maxi->getContentHash((int) $change['index']), $nopic->getContentHash((int) $change['oldIndex']));
            $paths[] = $change['path'];
        }
        $sorted = $paths;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $paths);
    }

    public function testDiffReportsAddedAndRemoved(): void
    {
        $file = __DIR__ . '/../installgentoo_en_all_nopic_2019-09.zim';
        $other = __DIR__ . '/../openZIM_wikiciv_en_all_maxi.zim';
        if (!is_file($file) || !is_file($other)) {
            self::markTestSkipped('sample archives not present');
        }
        // two unrelated archives: every path is added or removed, except shared ones
        $new = ZimArchive::open($file);
        $old = ZimArchive::open($other);
        $newPaths = array_map(fn ($e) => $e->path, iterator_to_array($new->articles(), false));
        $oldPaths = array_map(fn ($e) => $e->path, iterator_to_array($old->articles(), false));
        $byType = ['added' => [], 'removed' => [], 'changed' => []];
        foreach ($new->diff($old) as $change) {
            $byType[$change['change']][] = $change['path'];
        }
        self::assertSame(array_values(array_diff($newPaths, $oldPaths)), $byType['added']);
        self::assertSame(array_values(array_diff($oldPaths, $newPaths)), $byType['removed']);
        self::assertSame(array_values(array_intersect($newPaths, $oldPaths)), $byType['changed']);
    }
}
