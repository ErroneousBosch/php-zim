<?php

declare(strict_types=1);

namespace OpenZim;

use Symfony\Component\Process\Process;

/**
 * Cluster payload decompression for the codecs OpenZIM defines.
 *
 * Each codec uses its native PHP extension when available and falls back
 * to a CLI tool otherwise: python3 for zlib, zstd, bzip2 and xz for lzma.
 */
final class Decompressor
{
    // Cluster compression ids from https://openzim.org/wiki/ZIM_file_format
    // (0 and 1 both mean uncompressed; 2 and 3 are deprecated but readable).
    public const DEFAULT = 0;
    public const NONE = 1;
    public const ZLIB = 2;
    public const BZ2 = 3;
    public const LZMA = 4;
    public const ZSTD = 5;

    public static function decompress(string $data, int $codec): string
    {
        return match ($codec) {
            self::DEFAULT, self::NONE => $data,
            self::ZLIB => self::zlib($data),
            self::BZ2 => self::bz2($data),
            self::LZMA => self::cli($data, ['xz', '-dc']),
            self::ZSTD => self::zstd($data),
            default => throw new \RuntimeException("Unknown cluster compression id $codec"),
        };
    }

    private static function zlib(string $data): string
    {
        if (function_exists('gzuncompress')) {
            $out = @gzuncompress($data);
            if ($out !== false) {
                return $out;
            }
        }
        // gzip(1) rejects zlib-format streams, so the fallback is python3.
        return self::cli($data, ['python3', '-c', 'import sys,zlib; sys.stdout.buffer.write(zlib.decompress(sys.stdin.buffer.read()))']);
    }

    private static function zstd(string $data): string
    {
        if (function_exists('zstd_uncompress')) {
            $out = @zstd_uncompress($data);
            if ($out !== false) {
                return $out;
            }
        }
        return self::cli($data, ['zstd', '-dc']);
    }

    private static function bz2(string $data): string
    {
        if (function_exists('bzdecompress')) {
            $out = @bzdecompress($data);
            if (is_string($out)) {
                return $out;
            }
        }
        return self::cli($data, ['bzip2', '-dc']);
    }

    // shortcut: xz -dc handles .xz/.lzma containers; raw LZMA1-alone streams
    // from very old writers may fail — add ext-lzma support if that ever matters.
    /** @param list<string> $cmd */
    private static function cli(string $data, array $cmd): string
    {
        $process = new Process($cmd);
        $process->setInput($data);
        $process->mustRun(); // ProcessFailedException on non-zero exit
        return $process->getOutput();
    }
}
