<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\ZimArchive;
use OpenZim\ZimTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Synthetic archives (see ZimFixture): non-libzim layout and every spec codec id. */
final class ZimLayoutTest extends TestCase
{
    private const REDIRECTS = __DIR__ . '/fixtures/redirects.zim';

    private string $file = '';
    /** @var string[] */
    private array $dirs = [];

    protected function tearDown(): void
    {
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
        foreach ($this->dirs as $dir) {
            if (is_dir($dir)) {
                self::rrmdir($dir);
            }
        }
    }

    /** @return array<string, array{int, string|null}> codec id => [id, CLI compressor or null for none/zlib] */
    public static function codecs(): array
    {
        return [
            'none (1)' => [1, null],
            'zlib (2)' => [2, null],
            'bzip2 (3)' => [3, 'bzip2'],
            'lzma/xz (4)' => [4, 'xz'],
            'zstd (5)' => [5, 'zstd'],
        ];
    }

    #[DataProvider('codecs')]
    public function testReadsEveryEntryAndBlob(int $codec, ?string $tool): void
    {
        if ($tool !== null && !ZimTools::available($tool)) {
            self::markTestSkipped("`$tool` not installed; cannot build a codec $codec cluster");
        }
        $zim = $this->build($codec, static fn (string $data): string => match ($codec) {
            1 => $data,
            2 => (string) gzcompress($data),
            default => self::cliCompress((string) $tool, $data),
        });

        self::assertSame(4, $zim->getEntryCount());
        $entries = iterator_to_array($zim->entries());
        self::assertSame(['a.html', 'b.txt', 'c.html', 'd'], array_map(static fn ($e) => $e->path, $entries));
        foreach (ZimFixture::BLOBS as [$cluster, $blob, $content]) {
            self::assertSame($content, $zim->getBlob($cluster, $blob));
        }
        self::assertSame('<p>charlie</p>', $zim->getContent(2));
        self::assertSame('<html><body>alpha</body></html>', $zim->getContent(3), 'redirect resolves');

        $errors = array_filter($zim->validate(true), static fn (array $c): bool => !$c['ok'] && $c['level'] === 'error'
            && !str_starts_with($c['check'], 'zimcheck'));
        self::assertSame([], array_values($errors));
    }

    /** @return array<string, array{int}> */
    public static function extendedCodecs(): array
    {
        return ['none (1)' => [1], 'zlib (2)' => [2]];
    }

    #[DataProvider('extendedCodecs')]
    public function testReadsExtendedClusters(int $codec): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'zimfixture');
        ZimFixture::build(
            $this->file,
            $codec,
            static fn (string $d): string => $codec === 2 ? (string) gzcompress($d) : $d,
            extended: true,
        );
        $zim = ZimArchive::open($this->file);
        foreach (ZimFixture::BLOBS as [$cluster, $blob, $content]) {
            self::assertSame($content, $zim->getBlob($cluster, $blob));
        }
        try {
            $zim->getBlob(1, 2);
            self::fail('extended cluster 1 holds 2 blobs');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('holds 2 blobs', $e->getMessage());
        }
        $errors = array_filter($zim->validate(true), static fn (array $c): bool => !$c['ok'] && $c['level'] === 'error'
            && !str_starts_with($c['check'], 'zimcheck'));
        self::assertSame([], array_values($errors));
    }

    public function testEmptyTitleFallsBackToPath(): void
    {
        $zim = $this->build(1, static fn (string $d): string => $d);
        self::assertSame('b.txt', $zim->getEntry(1)->title);
        self::assertSame('Alpha', $zim->getEntry(0)->title);
    }

    public function testGetBlobRejectsIndexPastLastBlob(): void
    {
        $zim = $this->build(1, static fn (string $d): string => $d);
        self::assertSame('<p>charlie</p>', $zim->getBlob(1, 1));
        foreach ([2, -1] as $blob) {
            try {
                $zim->getBlob(1, $blob);
                self::fail("getBlob(1, $blob) must throw: cluster 1 holds 2 blobs");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('holds 2 blobs', $e->getMessage());
            }
        }
    }

    public function testClusterCacheBudgets(): void
    {
        $this->build(2, static fn (string $d): string => (string) gzcompress($d));
        // 0 disables caching, 1 byte evicts on every switch, default keeps both
        foreach ([0, 1, ZimArchive::DEFAULT_CLUSTER_CACHE_BYTES] as $budget) {
            $zim = ZimArchive::open($this->file, $budget);
            for ($round = 0; $round < 3; $round++) {
                foreach (ZimFixture::BLOBS as [$cluster, $blob, $content]) {
                    self::assertSame($content, $zim->getBlob($cluster, $blob), "budget $budget");
                }
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        ZimArchive::open($this->file, -1);
    }

    public function testUnresolvedRedirectHasNoContent(): void
    {
        $zim = $this->build(1, static fn (string $d): string => $d);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is a redirect');
        $zim->getContent(3, false);
    }

    /**
     * Reference values from zimdump 3.2.0 on tests/fixtures/redirects.zim
     * and its ALLCHARS variant (see make-redirects-zim.php).
     *
     * @return array<string, array{string, string, string}>
     */
    public static function redirectUrls(): array
    {
        return [
            'same directory' => ['a/b/r7', 'a/b/target.html', 'target.html'],
            'sibling directory' => ['a/c/r1', 'a/b/target.html', '../b/target.html'],
            'up one level' => ['a/r3', 'top', '../top'],
            'up two levels' => ['deep/er/r6', 'dir/index', '../../dir/index'],
            'down from root' => ['r2', 'a/b/target.html', 'a/b/target.html'],
            'utf-8 and reserved' => ['r4', 'x y%&é.html', 'x%20y%25%26%C3%A9.html'],
            'colon' => ['r', 'Module:Tree_chart', 'Module%3ATree_chart'],
            'kept punctuation' => ['r', "a!~*'()-_.b", "a!~*'()-_.b"],
            'escaped punctuation' => ['r', '"#$+,;<=>?@[\\]^`{|}', '%22%23%24%2B%2C%3B%3C%3D%3E%3F%40%5B%5C%5D%5E%60%7B%7C%7D'],
        ];
    }

    #[DataProvider('redirectUrls')]
    public function testRedirectUrlMatchesZimdump(string $from, string $to, string $url): void
    {
        $method = new \ReflectionMethod(ZimArchive::class, 'relativeUrl');
        self::assertSame($url, $method->invoke(null, $from, $to));
    }

    public function testExtractWritesRedirectPagesLikeZimdump(): void
    {
        $zim = ZimArchive::open(self::REDIRECTS);
        $dir = $this->tempDir();
        // 4 content entries + 8 redirect pages; X/ listing stays out
        self::assertSame(12, $zim->extract($dir));
        self::assertSame(
            '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" />'
            . '<meta http-equiv="refresh" content="0;url=../b/target.html" /></head><body></body></html>',
            file_get_contents("$dir/a/c/r1"),
        );
        // chains point at the final target
        self::assertStringContainsString('url=a/b/target.html"', (string) file_get_contents("$dir/r5"));

        $plain = $this->tempDir();
        self::assertSame(4, $zim->extract($plain, redirects: false));
        self::assertFileDoesNotExist("$plain/r2");
    }

    public function testExtractParksCollisionsLikeZimdump(): void
    {
        $dir = $this->tempDir();
        self::assertSame(8, ZimArchive::open(__DIR__ . '/fixtures/collisions.zim')->extract($dir));
        self::assertStringEqualsFile("$dir/_exceptions/a%2fb", 'AB');
        // a path ending in '/' cannot be a file
        self::assertStringEqualsFile("$dir/_exceptions/d%2f", 'DIR');
        // zimdump computes redirect URLs from the original paths, even for
        // pages parked in (or pointing into) _exceptions/
        self::assertStringContainsString('url=../top"', (string) file_get_contents("$dir/_exceptions/a%2fr"));
        self::assertStringContainsString('url=a/b"', (string) file_get_contents("$dir/r"));
    }

    /** Byte-for-byte comparison with the real tool, when installed. */
    public function testExtractMatchesZimdumpOutput(): void
    {
        if (!ZimTools::available('zimdump')) {
            self::markTestSkipped('zimdump not installed');
        }
        $archives = [
            self::REDIRECTS,
            __DIR__ . '/fixtures/collisions.zim',
            __DIR__ . '/../openZIM_wikiciv_en_all_maxi.zim',
            // format 5.0, old namespaces and xz; see OldFormatZimArchiveTest
            __DIR__ . '/../installgentoo_en_all_nopic_2019-09.zim',
            __DIR__ . '/../installgentoo_en_all_maxi_2019-09.zim',
        ];
        foreach ($archives as $archive) {
            if (!is_file($archive)) {
                continue;
            }
            $ours = $this->tempDir();
            ZimArchive::open($archive)->extract($ours);
            $theirs = $this->tempDir();
            (new Process(['zimdump', 'dump', '--dir=' . $theirs, $archive]))->mustRun();
            self::assertSame(self::tree($theirs), self::tree($ours), basename($archive));
        }
    }

    public function testMissingMainEntryIsNotAnError(): void
    {
        // 0xFFFFFFFF means "no main page" in the spec
        $checks = array_column(ZimArchive::open(self::REDIRECTS)->validate(), null, 'check');
        self::assertTrue($checks['main-entry']['ok'], $checks['main-entry']['message']);
        self::assertNull(ZimArchive::open(self::REDIRECTS)->getMainEntry());
    }

    public function testChecksumCoversOnlyBytesBeforeChecksumPos(): void
    {
        $this->build(1, static fn (string $d): string => $d);
        // bytes after the stored MD5 are not part of the checksummed range
        file_put_contents($this->file, 'trailing junk', FILE_APPEND);
        $checks = array_column(ZimArchive::open($this->file)->validate(), null, 'check');
        self::assertTrue($checks['checksum']['ok'], $checks['checksum']['message']);
    }

    public function testExtractNewNamespaceSchemeWritesContentAtRoot(): void
    {
        $zim = $this->build(1, static fn (string $d): string => $d);
        $dir = $this->tempDir();
        // 3 content entries + the redirect page for C/d
        self::assertSame(4, $zim->extract($dir));
        self::assertStringContainsString('url=a.html"', (string) file_get_contents("$dir/d"));
        self::assertStringEqualsFile("$dir/a.html", '<html><body>alpha</body></html>');
        self::assertStringEqualsFile("$dir/c.html", '<p>charlie</p>');
        self::assertDirectoryDoesNotExist("$dir/C");
    }

    public function testExtractOldNamespaceSchemeUsesNamespaceDirectories(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'zimfixture');
        ZimFixture::build($this->file, 1, static fn (string $d): string => $d, minor: 0);
        $dir = $this->tempDir();
        self::assertSame(4, ZimArchive::open($this->file)->extract($dir));
        self::assertStringEqualsFile("$dir/C/a.html", '<html><body>alpha</body></html>');
        self::assertStringContainsString('url=a.html"', (string) file_get_contents("$dir/C/d"));
        self::assertFileDoesNotExist("$dir/a.html");
    }

    public function testExtractThrowsWhenAFileCannotBeWritten(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores directory permissions');
        }
        $zim = $this->build(1, static fn (string $d): string => $d);
        $dir = $this->tempDir();
        chmod($dir, 0o555);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Cannot write');
            $zim->extract($dir);
        } finally {
            chmod($dir, 0o755);
        }
    }

    /** @param callable(string): string $compress */
    private function build(int $codec, callable $compress): ZimArchive
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'zimfixture');
        ZimFixture::build($this->file, $codec, $compress);
        return ZimArchive::open($this->file);
    }

    /** Fresh directory removed in tearDown(). */
    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/zimextract-' . bin2hex(random_bytes(6));
        mkdir($dir);
        return $this->dirs[] = $dir;
    }

    /** @return array<string, string> relative path => md5 of every file under $dir */
    private static function tree(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[substr($file->getPathname(), strlen($dir) + 1)] = (string) md5_file($file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    private static function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $path = "$dir/$item";
                is_dir($path) ? self::rrmdir($path) : unlink($path);
            }
        }
        rmdir($dir);
    }

    private static function cliCompress(string $tool, string $data): string
    {
        $process = new Process([$tool, '-c']);
        $process->setInput($data);
        $process->mustRun();
        return $process->getOutput();
    }
}
