<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\ZimArchive;
use OpenZim\ZimTools;
use PHPUnit\Framework\TestCase;

final class ZimArchiveTest extends TestCase
{
    private const ZIM = __DIR__ . '/../openZIM_wikiciv_en_all_maxi.zim';
    private const EXTRACT_DIR = __DIR__ . '/.extract-test';

    private static ?ZimArchive $zim = null;

    private static function zim(): ZimArchive
    {
        return self::$zim ?? throw new \LogicException('setUpBeforeClass did not load the sample');
    }

    public static function setUpBeforeClass(): void
    {
        if (!is_file(self::ZIM)) {
            self::markTestSkipped('Sample ZIM file not present');
        }
        self::$zim = ZimArchive::open(self::ZIM);
    }

    protected function tearDown(): void
    {
        if (is_dir(self::EXTRACT_DIR)) {
            self::rrmdir(self::EXTRACT_DIR);
        }
    }

    public function testHeader(): void
    {
        $h = self::zim()->getHeader();
        self::assertSame(6, $h['major']);
        self::assertSame(3, $h['minor']);
        self::assertSame(791, $h['articleCount']);
        self::assertSame(4, $h['clusterCount']);
        self::assertSame(32, strlen(self::zim()->getUuid()));
    }

    public function testEntryCountAndMainEntry(): void
    {
        self::assertSame(791, self::zim()->getEntryCount());
        $main = self::zim()->getMainEntry();
        self::assertNotNull($main);
        self::assertSame('mainPage', $main->path);
        self::assertSame('W', $main->namespace);
        self::assertTrue($main->isRedirect);
    }

    public function testFirstEntry(): void
    {
        $entry = self::zim()->getEntry(0);
        self::assertSame('C', $entry->namespace);
        self::assertSame('text/html', $entry->mimeType);
        self::assertNotSame('', $entry->path);
        self::assertNotSame('', $entry->title);
    }

    public function testFindEntry(): void
    {
        $first = self::zim()->getEntry(0);
        $found = self::zim()->findEntry($first->path, 'C');
        self::assertNotNull($found);
        self::assertSame($first->index, $found->index);
        self::assertNull(self::zim()->findEntry('no/such/path', 'C'));
    }

    public function testGetMetadata(): void
    {
        $meta = self::zim()->getMetadata();
        self::assertSame([
            'Counter', 'Creator', 'Date', 'Description', 'Flavour', 'Language',
            'Name', 'Publisher', 'Scraper', 'Source', 'Tags', 'Title',
        ], array_keys($meta));
        self::assertSame('WikiCiv', $meta['Title']);
        self::assertSame('wikiciv_en_all', $meta['Name']);
        self::assertSame('eng', $meta['Language']);
        self::assertSame('mwoffliner 1.17.2', $meta['Scraper']);
        self::assertSame($meta, self::zim()->getMetadata());

        // binary items are left out of getMetadata() but readable one by one
        $png = self::zim()->getMetadataItem('Illustration_48x48@1');
        self::assertNotNull($png);
        self::assertStringStartsWith("\x89PNG", $png);
        self::assertSame('WikiCiv', self::zim()->getMetadataItem('Title'));
        self::assertNull(self::zim()->getMetadataItem('NoSuchItem'));
    }

    public function testArticles(): void
    {
        $zim = self::zim();
        $articles = iterator_to_array($zim->articles());
        self::assertCount(400, $articles);
        $previous = -1;
        foreach ($articles as $index => $entry) {
            self::assertSame($index, $entry->index);
            self::assertGreaterThan($previous, $index);
            self::assertSame(['C', 'text/html', false], [$entry->namespace, $entry->mimeType, $entry->isRedirect]);
            $previous = $index;
        }
        // matches a filter over every entry
        $expected = 0;
        foreach ($zim->entries() as $entry) {
            $expected += (int) ($entry->namespace === 'C' && !$entry->isRedirect && $entry->mimeType === 'text/html');
        }
        self::assertSame($expected, count($articles));

        // every article here is a front article (v1 lists them plus 41 redirects)
        self::assertSame(array_keys($articles), array_keys(iterator_to_array($zim->articles(frontOnly: true))));

        // cluster order: same set, non-decreasing cluster numbers
        $byCluster = iterator_to_array($zim->articles(clusterOrder: true));
        self::assertEqualsCanonicalizing(array_keys($articles), array_keys($byCluster));
        $clusters = array_map(fn ($e) => $e->clusterNum, array_values($byCluster));
        $sorted = $clusters;
        sort($sorted);
        self::assertSame($sorted, $clusters);
    }

    public function testArchiveKeyHashAndChunkIds(): void
    {
        $zim = self::zim();
        self::assertSame('wikiciv_en_all/maxi', $zim->getArchiveKey());

        $index = $zim->findEntry('Water', 'C')?->index;
        self::assertNotNull($index);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $zim->getContentHash($index));
        self::assertSame($zim->getContentHash($index), $zim->getContentHash($index));
        self::assertNotSame($zim->getContentHash($index), $zim->getContentHash($index + 1));

        $chunks = $zim->getChunks($index);
        $ids = array_column($chunks, 'id');
        self::assertCount(count($chunks), array_unique($ids));
        // ids are reproducible from a fresh handle
        self::assertSame($ids, array_column(ZimArchive::open(self::ZIM)->getChunks($index), 'id'));
    }

    public function testDiffAgainstItselfIsEmpty(): void
    {
        self::assertSame([], iterator_to_array(self::zim()->diff(ZimArchive::open(self::ZIM)), false));
    }

    public function testSourceUrl(): void
    {
        $zim = self::zim();
        $water = $zim->findEntry('Water', 'C');
        self::assertNotNull($water);
        self::assertSame('https://wikiciv.org/index.php/Water', $zim->getSourceUrl($water->index));
        // a meta-refresh stub has no canonical link
        $metal = $zim->findEntry('Metal', 'C');
        self::assertNotNull($metal);
        self::assertNull($zim->getSourceUrl($metal->index));
        // non-HTML entries of a mwoffliner archive have no source URL
        $listing = $zim->findEntry('listing/titleOrdered/v1', 'X');
        self::assertNotNull($listing);
        self::assertNull($zim->getSourceUrl($listing->index));
    }

    public function testArticleFilters(): void
    {
        $zim = self::zim();
        $paths = self::paths(...);

        $modules = $paths($zim->articles(include: '~^Module:~'));
        $rest = $paths($zim->articles(exclude: '~^Module:~'));
        self::assertNotEmpty($modules);
        self::assertSame(400, count($modules) + count($rest));
        foreach ($modules as $path) {
            self::assertStringStartsWith('Module:', $path);
        }
        self::assertSame([], $paths($zim->articles(include: '~^Module:~', exclude: '~^Module:~')));

        // contentOnly drops the meta-refresh stub C/Metal, in either order
        $content = $paths($zim->articles(contentOnly: true));
        self::assertCount(399, $content);
        self::assertNotContains('Metal', $content);
        self::assertEqualsCanonicalizing($content, $paths($zim->articles(clusterOrder: true, contentOnly: true)));
    }

    /**
     * @param iterable<int, \OpenZim\Dirent> $articles
     * @return list<string>
     */
    private static function paths(iterable $articles): array
    {
        $paths = [];
        foreach ($articles as $entry) {
            $paths[] = $entry->path;
        }
        return $paths;
    }

    public function testResumeAfterContinuesInEitherOrder(): void
    {
        $zim = self::zim();
        foreach ([false, true] as $clusterOrder) {
            $all = array_keys(iterator_to_array($zim->articles(clusterOrder: $clusterOrder, contentOnly: true)));
            foreach ([0, 1, 57, 200, count($all) - 2, count($all) - 1] as $k) {
                $rest = array_keys(iterator_to_array(
                    $zim->articles(clusterOrder: $clusterOrder, contentOnly: true, resumeAfter: $all[$k]),
                ));
                self::assertSame(array_slice($all, $k + 1), $rest, "clusterOrder=" . var_export($clusterOrder, true) . " k=$k");
            }
        }
    }

    public function testShardsPartitionByCluster(): void
    {
        $zim = self::zim();
        foreach ([false, true] as $clusterOrder) {
            $all = array_keys(iterator_to_array($zim->articles(clusterOrder: $clusterOrder)));
            $union = [];
            $clustersSeen = [];
            for ($k = 0; $k < 3; $k++) {
                $shard = iterator_to_array($zim->articles(clusterOrder: $clusterOrder, shard: $k, shards: 3));
                // a shard keeps the full run's relative order
                self::assertSame(array_values(array_intersect($all, array_keys($shard))), array_keys($shard));
                foreach ($shard as $entry) {
                    $owner = $clustersSeen[$entry->clusterNum] ??= $k;
                    self::assertSame($k, $owner, "cluster {$entry->clusterNum} in two shards");
                }
                $union = [...$union, ...array_keys($shard)];
            }
            self::assertCount(count($all), $union);
            self::assertEqualsCanonicalizing($all, $union);
        }

        // shards resume independently
        $shard1 = array_keys(iterator_to_array($zim->articles(clusterOrder: true, shard: 1, shards: 2)));
        if (count($shard1) > 1) {
            self::assertSame(
                array_slice($shard1, 1),
                array_keys(iterator_to_array($zim->articles(clusterOrder: true, shard: 1, shards: 2, resumeAfter: $shard1[0]))),
            );
        }
    }

    public function testResumeAndShardArgumentsAreChecked(): void
    {
        $zim = self::zim();
        $redirect = null;
        foreach ($zim->entries() as $entry) {
            if ($entry->isRedirect) {
                $redirect = $entry->index;
                break;
            }
        }
        self::assertNotNull($redirect);
        foreach ([
            fn () => $zim->articles(shard: 2, shards: 2),
            fn () => $zim->articles(shard: -1, shards: 2),
            fn () => $zim->articles(shards: 0),
            fn () => $zim->articles(resumeAfter: -1),
            fn () => $zim->articles(resumeAfter: $zim->getEntryCount()),
            fn () => $zim->articles(resumeAfter: $redirect),
        ] as $i => $call) {
            try {
                $call();
                self::fail("call $i did not throw");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAliasesFromRedirects(): void
    {
        $zim = self::zim();
        $aliases = function (string $path) use ($zim): array {
            $entry = $zim->findEntry($path, 'C');
            self::assertNotNull($entry, $path);
            return $zim->getAliases($entry->index);
        };
        self::assertSame(['Cilantro'], $aliases('Coriander'));
        self::assertSame(['Arrow', 'Bow'], $aliases('Bow_and_arrow'));
        self::assertSame([], $aliases('Water'));
        // asking with a redirect answers for its target
        self::assertSame(['Cilantro'], $aliases('Cilantro'));

        $articles = 0;
        $total = 0;
        foreach ($zim->articles() as $index => $entry) {
            $list = $zim->getAliases($index);
            foreach ($list as $alias) {
                self::assertNotSame(mb_strtolower($entry->title), mb_strtolower($alias));
            }
            self::assertSame(count($list), count(array_unique(array_map('mb_strtolower', $list))));
            $articles += (int) ($list !== []);
            $total += count($list);
        }
        // 41 redirects; 15 only repeat their target's title
        self::assertSame([24, 25], [$articles, $total]);
    }

    public function testAliasesFollowRedirectChains(): void
    {
        $zim = ZimArchive::open(__DIR__ . '/fixtures/redirects.zim');
        $target = $zim->findEntry('a/b/target.html', 'C');
        self::assertNotNull($target);
        // r5 reaches the target through r2
        self::assertSame(['a/b/r7', 'a/c/r1', 'r2', 'r5'], $zim->getAliases($target->index));
        $top = $zim->findEntry('top', 'C');
        self::assertNotNull($top);
        self::assertSame(['a/r3', 'q"<>'], $zim->getAliases($top->index));
    }

    public function testLinks(): void
    {
        $zim = self::zim();
        $water = $zim->findEntry('Water', 'C');
        self::assertNotNull($water);
        $links = $zim->getLinks($water->index);
        $byPath = array_column(array_filter($links, fn ($l) => $l['index'] !== null), null, 'path');
        self::assertSame(['Energy', 'energy'], [$byPath['Energy']['title'], $byPath['Energy']['text']]);
        self::assertArrayHasKey('Ice', $byPath);
        self::assertArrayHasKey('Snow', $byPath);
        foreach ($links as $link) {
            if ($link['index'] === null) {
                self::assertMatchesRegularExpression('#^(https?:)?//#', $link['href']);
            } else {
                self::assertNotSame($water->index, $link['index']);
                self::assertFalse($zim->getEntry($link['index'])->isRedirect);
            }
            self::assertStringStartsNotWith('#', $link['href']);
        }
        // one item per target
        $targets = array_filter(array_column($links, 'index'));
        self::assertSame(count($targets), count(array_unique($targets)));
        // the whole page adds navigation links on top of the content's
        $whole = $zim->getLinks($water->index, clean: false);
        self::assertGreaterThan(count($links), count($whole));

        // a link to a redirect resolves to the article
        $activities = $zim->findEntry('Activities', 'C');
        self::assertNotNull($activities);
        $redirected = array_values(array_filter($zim->getLinks($activities->index), fn ($l) => $l['href'] === 'Simple_Machines'));
        self::assertCount(1, $redirected);
        self::assertSame('Simple_machines', $redirected[0]['path']);
    }

    public function testArticleFilterRejectsBadPatternsUpFront(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // throws on the call itself, before any iteration
        self::zim()->articles(exclude: 'no delimiters');
    }

    public function testHtmlContent(): void
    {
        foreach (self::zim()->entries() as $entry) {
            if ($entry->namespace === 'C' && $entry->mimeType === 'text/html' && !$entry->isRedirect) {
                $html = self::zim()->getContent($entry->index);
                self::assertGreaterThan(100, strlen($html));
                self::assertStringContainsString('<', $html);
                return;
            }
        }
        self::fail('No HTML entry found');
    }

    public function testGetMarkdown(): void
    {
        foreach (self::zim()->entries() as $entry) {
            if ($entry->namespace === 'C' && $entry->mimeType === 'text/html' && !$entry->isRedirect) {
                $html = self::zim()->getContent($entry->index);
                $md = self::zim()->getMarkdown($entry->index);
                self::assertNotSame('', $md);
                self::assertLessThan(strlen($html), strlen($md));
                self::assertStringNotContainsString('<div', $md);
                self::assertStringNotContainsString('<p>', $md);
                // setext heading underlines survive the conversion
                self::assertMatchesRegularExpression('/^=+$/m', $md);
                return;
            }
        }
        self::fail('No HTML entry found');
    }

    public function testCleanTextDropsWikiFurniture(): void
    {
        $zim = self::zim();
        $index = $zim->findEntry('Water', 'C')?->index;
        self::assertNotNull($index);

        $raw = $zim->getText($index, clean: false);
        $clean = $zim->getText($index);
        // whole-page text: citation markers and the reference list, but never script source
        self::assertMatchesRegularExpression('/\[\d+\]/', $raw);
        self::assertStringContainsString('Retrieved', $raw);
        self::assertStringNotContainsString('RLCONF', $raw);

        self::assertStringStartsWith('A globule of liquid water', $clean);
        self::assertStringContainsString('Water (chemical formula H2O) is an inorganic', $clean);
        self::assertDoesNotMatchRegularExpression('/\[\d+\]/', $clean);
        self::assertStringNotContainsString('Retrieved', $clean);
        self::assertStringNotContainsString('<', $clean);

        $html = $zim->getCleanHtml($index);
        self::assertStringNotContainsString('mw-references-wrap', $html);
        self::assertStringNotContainsString('zim-footer', $html);
        $markdown = $zim->getMarkdown($index, clean: true);
        self::assertStringNotContainsString('Retrieved', $markdown);
        self::assertLessThan(strlen($zim->getMarkdown($index)), strlen($markdown));
    }

    public function testImageAltTextAndCaptions(): void
    {
        $zim = self::zim();
        $biomass = $zim->findEntry('Biomass', 'C');
        self::assertNotNull($biomass);
        $images = $zim->getReferences($biomass->index, ['image']);
        $first = $images[0];
        self::assertSame('Tree trunk from a birds-eye view', $first['alt']);
        self::assertSame('Tree trunk', $first['caption']);
        $logo = array_values(array_filter($images, static fn (array $r): bool => $r['alt'] === 'Wikipedia logo'));
        self::assertNotSame([], $logo);
        self::assertNull($logo[0]['caption']);

        $text = $zim->getText($biomass->index);
        self::assertStringStartsWith("[Image: Tree trunk from a birds-eye view]\n\nTree trunk\n\n", $text);
        self::assertStringNotContainsString('Wikipedia logo', $text);
        self::assertStringNotContainsString('[Image:', $zim->getText($biomass->index, images: false));
        self::assertStringContainsString('[Image: Tree trunk', $zim->getChunks($biomass->index)[0]->text);
    }

    public function testGetReferences(): void
    {
        $refs = self::zim()->getReferences(0);
        self::assertNotSame([], $refs);
        $types = array_unique(array_column($refs, 'type'));
        self::assertContains('image', $types);
        self::assertContains('css', $types);
        self::assertContains('script', $types);
        // internal references resolve; anything unresolved must be an external URL
        $resolved = array_filter($refs, static fn (array $r): bool => $r['index'] !== null);
        self::assertNotSame([], $resolved);
        foreach ($refs as $ref) {
            if ($ref['index'] === null) {
                self::assertMatchesRegularExpression('#^([a-z][a-z0-9+.-]*:|//)#i', $ref['reference']);
            }
        }

        // filter by type
        $images = self::zim()->getReferences(0, ['image']);
        self::assertNotSame([], $images);
        self::assertLessThan(count($refs), count($images));
        foreach ($images as $ref) {
            self::assertSame('image', $ref['type']);
        }

        // filter by extension, with and without the leading dot
        foreach ([['css'], ['.css']] as $filter) {
            $css = self::zim()->getReferences(0, $filter);
            self::assertNotSame([], $css);
            foreach ($css as $ref) {
                self::assertSame('css', $ref['extension']);
            }
        }

        // alt text and captions come with <img> references only
        foreach ($refs as $ref) {
            if ($ref['type'] !== 'image') {
                self::assertNull($ref['alt']);
            }
        }

        // non-HTML entries carry no references
        foreach (self::zim()->entries() as $entry) {
            if ($entry->mimeType === 'image/webp' && !$entry->isRedirect) {
                self::assertSame([], self::zim()->getReferences($entry->index));
                break;
            }
        }

        // percent-encoded references (even doubly encoded ones) still resolve
        $encoded = array_filter(
            self::zim()->getReferences(16),
            static fn (array $r): bool => str_contains($r['reference'], '%252C'),
        );
        self::assertNotSame([], $encoded);
        foreach ($encoded as $ref) {
            self::assertNotNull($ref['index']);
        }
    }

    public function testRedirectResolution(): void
    {
        foreach (self::zim()->entries() as $entry) {
            if ($entry->isRedirect && $entry->redirectIndex !== null) {
                self::assertSame(
                    self::zim()->getContent($entry->redirectIndex),
                    self::zim()->getContent($entry->index),
                );
                return;
            }
        }
        self::fail('No redirect found');
    }

    public function testValidateDeep(): void
    {
        $checks = self::zim()->validate(true);
        $nativeErrors = array_values(array_filter(
            $checks,
            static fn (array $c): bool => !$c['ok'] && $c['level'] === 'error'
                && !str_starts_with($c['check'], 'zimcheck'),
        ));
        self::assertSame([], $nativeErrors, 'validate(deep) native checks must pass on the sample archive');
        if (!ZimTools::available('zimcheck')) {
            return;
        }
        // zimcheck's verdicts on the sample differ by version (see README,
        // "zim-tools versions"): libzim up to at least 9.2.3 rejects the
        // missing header title index and zimcheck < 3.8 reports a false
        // url_internal for Lua text in a <pre>. What validate() guarantees is
        // a faithful merge of zimcheck's two runs, whatever they say.
        $expected = [];
        foreach (['integrity' => ZimTools::ZIMCHECK_INTEGRITY, 'content' => ZimTools::ZIMCHECK_CONTENT] as $run => $flags) {
            $report = ZimTools::zimcheck(self::ZIM, $flags);
            foreach ($report->findings as $finding) {
                $expected[] = ['zimcheck.' . $finding['check'], false, $finding['level']];
            }
            if ($report->findings === []) {
                $expected[] = ["zimcheck.$run", $report->passed, null];
            }
        }
        $merged = [];
        $integrity = null;
        foreach ($checks as $c) {
            if (str_starts_with($c['check'], 'zimcheck')) {
                $merged[] = [$c['check'], $c['ok'], str_starts_with($c['check'], 'zimcheck.') && !in_array($c['check'], ['zimcheck.integrity', 'zimcheck.content'], true) ? $c['level'] : null];
                if ($c['check'] === 'zimcheck.integrity') {
                    $integrity = $c;
                }
            }
        }
        self::assertSame($expected, $merged, 'validate(true) must merge exactly what zimcheck ' . ZimTools::version('zimcheck') . ' reports');
        self::assertNotNull($integrity, 'the integrity verdict is always reported');
        self::assertStringContainsString('zimcheck ' . ZimTools::version('zimcheck'), $integrity['message']);
        if (!$integrity['ok']) {
            // the sample's only integrity issue is the missing header title
            // index, which current writers omit: a warning, not an error
            self::assertSame('warning', $integrity['level']);
            self::assertStringContainsString('title index', $integrity['message']);
        }
    }

    public function testExtract(): void
    {
        // like zimdump: only the C namespace (733 contents + 41 redirect
        // pages); M/ metadata and X/ indexes stay out of the tree
        self::assertSame(774, self::zim()->extract(self::EXTRACT_DIR));
        self::assertStringContainsString('url=Bow_and_arrow"', (string) file_get_contents(self::EXTRACT_DIR . '/Arrow'));
        self::assertFileDoesNotExist(self::EXTRACT_DIR . '/Counter');
        self::assertFileDoesNotExist(self::EXTRACT_DIR . '/fulltext/xapian');
        self::assertFileExists(self::EXTRACT_DIR . '/Module:Tree_chart');
        // colliding "Module:Tree_chart/data" is parked under _exceptions/ like zimdump
        self::assertFileExists(self::EXTRACT_DIR . '/_exceptions/Module:Tree_chart%2fdata');
    }

    public function testRejectsNonZim(): void
    {
        $file = self::EXTRACT_DIR . '.notzim';
        file_put_contents($file, 'not a zim file');
        try {
            self::expectException(\RuntimeException::class);
            ZimArchive::open($file);
        } finally {
            @unlink($file);
        }
    }

    private static function rrmdir(string $dir): void
    {
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? self::rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
