<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\JsonlExporter;
use OpenZim\ZimArchive;
use PHPUnit\Framework\TestCase;

final class JsonlExporterTest extends TestCase
{
    private const ZIM = __DIR__ . '/../openZIM_wikiciv_en_all_maxi.zim';
    private const BIN = __DIR__ . '/../bin/zim2jsonl';

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/zim2jsonl-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private static function line(int $index, string $padding = ''): string
    {
        return json_encode(['id' => "x$index", 'index' => $index, 'text' => $padding], JSON_THROW_ON_ERROR) . "\n";
    }

    private static function indexOf(string $line): int
    {
        $record = json_decode($line, true);
        self::assertIsArray($record);
        self::assertIsInt($record['index'] ?? null);
        return $record['index'];
    }

    private function file(string $content): string
    {
        $file = $this->dir . '/out.jsonl';
        file_put_contents($file, $content);
        return $file;
    }

    public function testResumePointDropsThePartialLastArticle(): void
    {
        $complete = self::line(7) . self::line(7) . self::line(3);
        // a partial line, and the complete lines of the same (unfinished) article, go
        $file = $this->file($complete . self::line(9) . substr(self::line(9), 0, 10));
        self::assertSame(3, JsonlExporter::resumePoint($file));
        self::assertSame($complete, file_get_contents($file));

        // a clean end still redoes the last article: it may have been cut between lines
        $file = $this->file($complete);
        self::assertSame(7, JsonlExporter::resumePoint($file));
        self::assertSame(self::line(7) . self::line(7), file_get_contents($file));
    }

    public function testResumePointWithNothingComplete(): void
    {
        foreach (['', '{"id":', self::line(4) . self::line(4), self::line(4) . '{"i'] as $content) {
            $file = $this->file($content);
            self::assertNull(JsonlExporter::resumePoint($file));
            self::assertSame('', file_get_contents($file));
        }
    }

    public function testResumePointReadsPastLargeArticles(): void
    {
        // the last article's lines exceed the 64 KiB first read window
        $big = str_repeat(self::line(12, str_repeat('a', 20000)), 5);
        $file = $this->file(self::line(2) . self::line(5) . $big . 'partial');
        self::assertSame(5, JsonlExporter::resumePoint($file));
        self::assertSame(self::line(2) . self::line(5), file_get_contents($file));
    }

    public function testResumePointRejectsForeignFiles(): void
    {
        $this->expectException(\RuntimeException::class);
        JsonlExporter::resumePoint($this->file("not json\n"));
    }

    public function testRecords(): void
    {
        if (!is_file(self::ZIM)) {
            self::markTestSkipped('Sample ZIM file not present');
        }
        $zim = ZimArchive::open(self::ZIM);
        $coriander = $zim->findEntry('Coriander', 'C');
        self::assertNotNull($coriander);
        $records = (new JsonlExporter($zim, 500))->records($coriander->index, $coriander);
        self::assertGreaterThan(1, count($records));
        $first = $records[0];
        self::assertSame(
            ['id', 'archive', 'index', 'path', 'title', 'url', 'language', 'headings', 'ordinal', 'text', 'embed_text', 'aliases'],
            array_keys($first),
        );
        self::assertSame('wikiciv_en_all/maxi', $first['archive']);
        self::assertSame('https://wikiciv.org/index.php/Coriander', $first['url']);
        self::assertSame('eng', $first['language']);
        self::assertSame(['Cilantro'], $first['aliases']);
        self::assertStringStartsWith("Coriander\n\n", $first['embed_text']);
        foreach ($records as $i => $record) {
            self::assertSame($i, $record['ordinal']);
            self::assertLessThanOrEqual(500, mb_strlen($record['text']));
        }
        self::assertSame([], (new JsonlExporter($zim, aliases: false))->records($coriander->index, $coriander)[0]['aliases']);
    }

    public function testCommandExportsAndResumesByteForByte(): void
    {
        if (!is_file(self::ZIM)) {
            self::markTestSkipped('Sample ZIM file not present');
        }
        $full = $this->dir . '/full.jsonl';
        $part = $this->dir . '/part.jsonl';
        $run = function (string ...$args): void {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::BIN) . ' '
                . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
            exec($command, $output, $code);
            self::assertSame(0, $code, implode("\n", $output));
        };
        // options after the archive name, as people type them
        $run(self::ZIM, '-o', $full, '--quiet', '--limit=60');
        $content = (string) file_get_contents($full);
        $lines = explode("\n", rtrim($content, "\n"));
        self::assertGreaterThan(60, count($lines));
        foreach ($lines as $line) {
            self::assertIsArray(json_decode($line, true));
        }
        // 60 articles, minus any whose cleaned content is empty (no chunks)
        $indexes = array_unique(array_map(self::indexOf(...), $lines));
        self::assertLessThanOrEqual(60, count($indexes));
        self::assertGreaterThan(55, count($indexes));

        foreach ([0, 1, intdiv(strlen($content), 3), strlen($content) - 1] as $cut) {
            file_put_contents($part, substr($content, 0, $cut));
            // the limit counts the resumed run only; 60 again covers the rest
            $run(self::ZIM, '--output', $part, '--resume', '--quiet', '--limit', '60');
            self::assertSame(
                $content,
                implode("\n", array_slice(explode("\n", (string) file_get_contents($part)), 0, count($lines))) . "\n",
                "cut at $cut",
            );
        }
    }

    public function testCommandRejectsBadOptions(): void
    {
        foreach ([['--shard', '2/2'], ['--max-chars', '0'], ['--bogus'], ['-o'], ['--resume']] as $args) {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::BIN) . ' ' . escapeshellarg(self::ZIM) . ' '
                . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
            exec($command, $output, $code);
            self::assertSame(2, $code, implode(' ', $args));
        }
    }
}
