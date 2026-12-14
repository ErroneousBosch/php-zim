<?php

declare(strict_types=1);

namespace OpenZim\Tests;

use OpenZim\Decompressor;
use OpenZim\ZimTools;
use PHPUnit\Framework\TestCase;

final class DecompressorTest extends TestCase
{
    private const MESSAGE = "php-zim cli fallback test\n";
    private const FIX_ZLIB = 'eJwryCjQrcrMVUjOyVRIS8zJSUpMzlYoSS0u4QIAgRYJWA==';
    private const FIX_ZSTD = 'KLUv/SAa0QAAcGhwLXppbSBjbGkgZmFsbGJhY2sgdGVzdAo=';
    private const FIX_BZ2 = 'QlpoNDFBWSZTWZ3AptYAAArRgAAQQAI7bkwQIAAimhkYaEKGmmACg8SsS7KScsaJGoVbX8XckU4UJCdwKbWA';
    private const FIX_LZMA = '/Td6WFoAAATm1rRGAgAhARYAAAB0L+WjAQAZcGhwLXppbSBjbGkgZmFsbGJhY2sgdGVzdAoAAABQUeoOpYEebwABMhogGJQwH7bzfQEAAAAABFla';

    public function testCliFallbackWithoutExtensions(): void
    {
        foreach (['python3', 'zstd', 'bzip2', 'xz'] as $tool) {
            if (!ZimTools::available($tool)) {
                self::markTestSkipped("`$tool` not installed; cannot exercise the CLI fallback");
            }
        }
        // php -n drops ini-loaded extensions (zstd, bz2), so decompress()
        // must fall back to the CLI tools and still return the original data.
        foreach ([Decompressor::ZLIB, Decompressor::ZSTD, Decompressor::BZ2, Decompressor::LZMA] as $codec) {
            $fixture = match ($codec) {
                Decompressor::ZLIB => self::FIX_ZLIB,
                Decompressor::ZSTD => self::FIX_ZSTD,
                Decompressor::BZ2 => self::FIX_BZ2,
                Decompressor::LZMA => self::FIX_LZMA,
            };
            $code = sprintf(
                'require %s; echo OpenZim\\Decompressor::decompress(base64_decode(%s), %d);',
                var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
                var_export($fixture, true),
                $codec,
            );
            $out = shell_exec('php -n -r ' . escapeshellarg($code) . ' 2>&1');
            self::assertSame(self::MESSAGE, $out, "codec $codec must decompress without extensions");
        }
    }

    public function testUncompressedIdsReturnDataUnchanged(): void
    {
        // spec: both 0 (default) and 1 (none) mean uncompressed
        self::assertSame(self::MESSAGE, Decompressor::decompress(self::MESSAGE, 0));
        self::assertSame(self::MESSAGE, Decompressor::decompress(self::MESSAGE, 1));
    }

    public function testZlibCliMechanism(): void
    {
        // zlib is usually compiled into PHP, so reach the python3 fallback directly.
        $method = new \ReflectionMethod(Decompressor::class, 'cli');
        $out = $method->invoke(null, base64_decode(self::FIX_ZLIB), [
            'python3', '-c',
            'import sys,zlib; sys.stdout.buffer.write(zlib.decompress(sys.stdin.buffer.read()))',
        ]);
        self::assertSame(self::MESSAGE, $out);
    }
}
