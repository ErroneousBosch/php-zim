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
        $byCheck = [];
        foreach ($checks as $c) {
            $byCheck[$c['check']][] = $c;
        }
        // Same result on every zim-tools version: integrity and content run
        // separately, so content findings survive libzim's verdict. libzim
        // rejects the sample's missing header title index, which current
        // writers (mwoffliner here) omit: reported, but only as a warning.
        $integrity = $byCheck['zimcheck.integrity'][0] ?? null;
        self::assertNotNull($integrity, 'zimcheck integrity verdict must be reported; got ' . json_encode(array_keys($byCheck)));
        self::assertFalse($integrity['ok']);
        self::assertSame('warning', $integrity['level']);
        self::assertStringContainsString('title index', $integrity['message']);
        self::assertStringContainsString('zimcheck ' . ZimTools::version('zimcheck'), $integrity['message']);
        // the sample really is missing the link target Template:Clade/styles.css
        self::assertArrayHasKey('zimcheck.url_internal', $byCheck, 'zimcheck content findings must be merged; got ' . json_encode(array_keys($byCheck)));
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
