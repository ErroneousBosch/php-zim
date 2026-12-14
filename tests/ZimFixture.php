<?php

declare(strict_types=1);

namespace OpenZim\Tests;

/**
 * Builds tiny synthetic ZIM files for edge cases the bundled samples do not
 * cover.
 *
 * The layout is deliberately unlike libzim's current one: header, MIME list,
 * path pointer list, cluster pointer list, directory entries in *reverse*
 * pointer order, then clusters, then the MD5 checksum. Readers must not
 * assume that dirents follow pointer order or that data precedes the
 * pointer lists.
 *
 * Entries (pointer order): 0 C/a.html "Alpha" (cluster 0 blob 0),
 * 1 C/b.txt with an empty title (cluster 1 blob 0), 2 C/c.html "Charlie"
 * (cluster 1 blob 1), 3 C/d redirect to 0 "Delta". Cluster 0 is stored
 * uncompressed (codec 1); cluster 1 uses $codec.
 */
final class ZimFixture
{
    public const BLOBS = [
        [0, 0, '<html><body>alpha</body></html>'],
        [1, 0, 'bravo'],
        [1, 1, '<p>charlie</p>'],
    ];

    /**
     * @param callable(string): string $compress compresses cluster 1's blob data for $codec
     * @param int $minor header minor version: >= 1 is the new namespace scheme, 0 the old one
     * @param bool $extended cluster 1 uses 8-byte blob offsets (info bit 0x10)
     */
    public static function build(string $file, int $codec, callable $compress, int $minor = 1, bool $extended = false): void
    {
        $mimeList = "text/html\0text/plain\0\0";
        $dirents = [
            self::dirent(0, 'C', 0, 0, 'a.html', 'Alpha'),
            self::dirent(1, 'C', 1, 0, 'b.txt', ''),
            self::dirent(0, 'C', 1, 1, 'c.html', 'Charlie'),
            pack('vCaVV', 0xFFFF, 0, 'C', 0, 0) . "d\0Delta\0",
        ];
        $clusters = [
            "\x01" . self::blobData(['<html><body>alpha</body></html>']),
            chr(($codec & 0x0F) | ($extended ? 0x10 : 0)) . $compress(self::blobData(['bravo', '<p>charlie</p>'], $extended)),
        ];

        $mimePos = 80;
        $dirPtrPos = $mimePos + strlen($mimeList);
        $clusterPtrPos = $dirPtrPos + 8 * count($dirents);
        $pos = $clusterPtrPos + 8 * count($clusters);

        // dirents stored in reverse pointer order
        $direntOffsets = [];
        $direntArea = '';
        foreach (array_reverse(array_keys($dirents)) as $i) {
            $direntOffsets[$i] = $pos + strlen($direntArea);
            $direntArea .= $dirents[$i];
        }
        $pos += strlen($direntArea);
        $clusterOffsets = [];
        $clusterArea = '';
        foreach ($clusters as $n => $cluster) {
            $clusterOffsets[$n] = $pos + strlen($clusterArea);
            $clusterArea .= $cluster;
        }
        $checksumPos = $pos + strlen($clusterArea);
        ksort($direntOffsets);

        $header = 'ZIM' . "\x04"
            . pack('vv', 6, $minor)
            . str_repeat("\xAB", 16)
            . pack('VV', count($dirents), count($clusters))
            . pack('PPPP', $dirPtrPos, -1, $clusterPtrPos, $mimePos)
            . pack('VV', 0, 0xFFFFFFFF)
            . pack('P', $checksumPos);

        $body = $header . $mimeList
            . implode('', array_map(static fn (int $o): string => pack('P', $o), $direntOffsets))
            . implode('', array_map(static fn (int $o): string => pack('P', $o), $clusterOffsets))
            . $direntArea . $clusterArea;
        file_put_contents($file, $body . md5($body, true));
    }

    private static function dirent(int $mime, string $ns, int $cluster, int $blob, string $path, string $title): string
    {
        return pack('vCaVVV', $mime, 0, $ns, 0, $cluster, $blob) . "$path\0$title\0";
    }

    /** @param string[] $blobs */
    private static function blobData(array $blobs, bool $extended = false): string
    {
        $unit = $extended ? 8 : 4;
        $format = $extended ? 'P' : 'V';
        $offset = $unit * (count($blobs) + 1);
        $table = '';
        foreach ($blobs as $blob) {
            $table .= pack($format, $offset);
            $offset += strlen($blob);
        }
        return $table . pack($format, $offset) . implode('', $blobs);
    }
}
