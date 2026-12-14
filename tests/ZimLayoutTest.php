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
    private string $file = '';
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            self::rrmdir($this->dir);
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
        // 3 content entries; the redirect C/d carries no blob
        self::assertSame(3, $zim->extract($dir));
        self::assertStringEqualsFile("$dir/a.html", '<html><body>alpha</body></html>');
        self::assertStringEqualsFile("$dir/c.html", '<p>charlie</p>');
        self::assertDirectoryDoesNotExist("$dir/C");
    }

    public function testExtractOldNamespaceSchemeUsesNamespaceDirectories(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'zimfixture');
        ZimFixture::build($this->file, 1, static fn (string $d): string => $d, minor: 0);
        $dir = $this->tempDir();
        self::assertSame(3, ZimArchive::open($this->file)->extract($dir));
        self::assertStringEqualsFile("$dir/C/a.html", '<html><body>alpha</body></html>');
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
        $this->dir = sys_get_temp_dir() . '/zimextract-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        return $this->dir;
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
