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

    public function testFrontArticlesDropPaginatedTagListings(): void
    {
        $all = 0;
        foreach (self::zim()->articles() as $entry) {
            $all++;
        }
        $front = 0;
        $tagPages = 0;
        $pagedTagPages = 0;
        foreach (self::zim()->articles(frontOnly: true, clusterOrder: true) as $entry) {
            $front++;
            if (str_starts_with($entry->path, 'questions/tagged/')) {
                $tagPages++;
                $pagedTagPages += (int) str_contains($entry->path, '_page=');
            }
        }
        self::assertSame(177225, $all);
        // X/listing/titleOrdered/v1 lists 165653 entries, all of them articles
        self::assertSame(165653, $front);
        // sotoki lists each tag's first page as a front article, not its later pages
        self::assertSame(1011, $tagPages);
        self::assertSame(0, $pagedTagPages);
    }

    public function testCleanTextOfQuestionPage(): void
    {
        $zim = self::zim();
        $question = null;
        foreach ($zim->articles(frontOnly: true) as $entry) {
            if (preg_match('~^questions/\d+/~', $entry->path)) {
                $question = $entry;
                break;
            }
        }
        self::assertNotNull($question);
        $text = $zim->getText($question->index);
        self::assertStringStartsWith("Question\n\n", $text);
        self::assertMatchesRegularExpression('/^Answer \(score -?\d+(, accepted)?\)$/m', $text);
        self::assertStringNotContainsString('reputation score', $zim->getCleanHtml($question->index));
    }

    public function testSourceUrlOfQuestion(): void
    {
        $entry = self::zim()->findEntry('questions/1/how-do-i-install-a-new-non-load-bearing-wall-in-my-basement', 'C');
        self::assertNotNull($entry);
        self::assertSame(
            'https://diy.stackexchange.com/questions/1/how-do-i-install-a-new-non-load-bearing-wall-in-my-basement',
            self::zim()->getSourceUrl($entry->index),
        );
    }

    public function testContentOnlyKeepsQuestions(): void
    {
        $count = 0;
        foreach (self::zim()->articles(frontOnly: true, contentOnly: true) as $entry) {
            if (preg_match('~^questions/\d+/~', $entry->path) !== 1) {
                self::fail("{$entry->path} is not a question");
            }
            $count++;
        }
        // of 165653 front articles: 71792 user profiles, 1011 tag pages and 3 index pages go
        self::assertSame(92847, $count);
    }

    public function testShardsCoverContentOnly(): void
    {
        $total = 0;
        for ($k = 0; $k < 4; $k++) {
            foreach (self::zim()->articles(frontOnly: true, clusterOrder: true, contentOnly: true, shard: $k, shards: 4) as $entry) {
                self::assertSame($k, $entry->clusterNum % 4);
                $total++;
            }
        }
        self::assertSame(92847, $total);
    }

    public function testStackExchangeRedirectsAreNotAliases(): void
    {
        // its 244k redirects are a/<id> and q/<id> shortcuts without names
        $question = self::zim()->findEntry('questions/1/how-do-i-install-a-new-non-load-bearing-wall-in-my-basement', 'C');
        self::assertNotNull($question);
        self::assertSame([], self::zim()->getAliases($question->index));
    }

    public function testLinksBetweenQuestions(): void
    {
        $zim = self::zim();
        $source = $zim->findEntry('questions/263/are-tankless-water-heaters-worth-it-in-cold-climates', 'C');
        self::assertNotNull($source);
        // sotoki writes internal links as "//:None/../../questions/61/..."
        $links = array_values(array_filter(
            $zim->getLinks($source->index),
            fn ($l) => str_starts_with($l['href'], '//:None/../../questions/61/'),
        ));
        self::assertCount(1, $links);
        self::assertSame('questions/61/which-water-heater-types-do-you-recommend', $links[0]['path']);
        self::assertSame('Which water heater types do you recommend?', $links[0]['title']);
        self::assertSame('#75', $links[0]['fragment']);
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

    public function testClusterCacheStaysBounded(): void
    {
        // touching every cluster once must not keep them all decompressed
        // (~5.6 GB here); the bound is the 64 MiB default budget plus the
        // largest single cluster (~91 MB), with slack
        $clusters = self::zim()->getHeader()['clusterCount'];
        $before = memory_get_usage();
        for ($n = 0; $n < $clusters; $n++) {
            self::zim()->getBlob($n, 0);
        }
        $growth = memory_get_usage() - $before;
        self::assertLessThan(200 * 1024 * 1024, $growth, sprintf('retained %.0f MB after reading every cluster', $growth / 1e6));
    }

    public function testOpenDoesNotLoadPointerLists(): void
    {
        $before = memory_get_usage();
        $zim = ZimArchive::open(self::ZIM);
        $growth = memory_get_usage() - $before;
        self::assertSame(519277, $zim->getEntryCount());
        // 519k directory pointers as a PHP array cost ~8 MB+
        self::assertLessThan(1024 * 1024, $growth, sprintf('open() retained %.1f MB', $growth / 1e6));
    }

    public function testFindEntryIsLogarithmic(): void
    {
        $count = self::zim()->getEntryCount();
        $targets = [];
        foreach ([0, 1, intdiv($count, 2), $count - 2, $count - 1] as $i) {
            $targets[$i] = self::zim()->getEntry($i);
        }
        $start = hrtime(true);
        for ($round = 0; $round < 20; $round++) {
            foreach ($targets as $i => $entry) {
                $found = self::zim()->findEntry($entry->path, $entry->namespace);
                self::assertSame($i, $found?->index);
            }
        }
        $ms = (hrtime(true) - $start) / 1e6;
        // 100 lookups: a linear scan takes many seconds, binary search ~20 reads each
        self::assertLessThan(500, $ms, sprintf('100 lookups took %.0f ms', $ms));
        self::assertNull(self::zim()->findEntry('no/such/path', 'C'));
    }
}
