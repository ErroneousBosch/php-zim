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

    protected function tearDown(): void
    {
        if ($this->file !== '' && is_file($this->file)) {
            unlink($this->file);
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

    /** @param callable(string): string $compress */
    private function build(int $codec, callable $compress): ZimArchive
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'zimfixture');
        ZimFixture::build($this->file, $codec, $compress);
        return ZimArchive::open($this->file);
    }

    private static function cliCompress(string $tool, string $data): string
    {
        $process = new Process([$tool, '-c']);
        $process->setInput($data);
        $process->mustRun();
        return $process->getOutput();
    }
}
