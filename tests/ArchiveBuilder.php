<?php

declare(strict_types=1);

namespace OpenZim\Tests;

/**
 * Builds small format-6.1 ZIM files from a list of entries, laid out the way
 * libzim does (sorted dirents, one uncompressed cluster). Used to test
 * code that depends on a scraper's file layout without shipping its
 * (large, sometimes non-redistributable) archives.
 */
final class ArchiveBuilder
{
    /** @var array<string, array{mime: string, content: string, title: string}|array{redirect: string, title: string}> "NS/path" => entry */
    private array $entries = [];

    public function content(string $path, string $content, string $mime = 'text/html', string $title = '', string $namespace = 'C'): self
    {
        $this->entries["$namespace/$path"] = ['mime' => $mime, 'content' => $content, 'title' => $title];
        return $this;
    }

    public function redirect(string $path, string $target, string $title = ''): self
    {
        $this->entries["C/$path"] = ['redirect' => "C/$target", 'title' => $title];
        return $this;
    }

    /** @param array<string, string> $metadata */
    public function metadata(array $metadata): self
    {
        foreach ($metadata as $name => $value) {
            $this->content($name, $value, 'text/plain', namespace: 'M');
        }
        return $this;
    }

    public function write(string $file): void
    {
        $entries = $this->entries;
        ksort($entries, SORT_STRING);
        $keys = array_keys($entries);
        $indexOf = array_flip($keys);

        $mimes = [];
        $blobs = [];
        $dirents = [];
        foreach ($entries as $key => $entry) {
            $namespace = $key[0];
            $path = substr($key, 2);
            if (isset($entry['redirect'])) {
                $dirents[] = pack('vCaVV', 0xFFFF, 0, $namespace, 0, $indexOf[$entry['redirect']]) . "$path\0{$entry['title']}\0";
                continue;
            }
            $mimes[$entry['mime']] ??= count($mimes);
            $dirents[] = pack('vCaVVV', $mimes[$entry['mime']], 0, $namespace, 0, 0, count($blobs)) . "$path\0{$entry['title']}\0";
            $blobs[] = $entry['content'];
        }

        $offset = 4 * (count($blobs) + 1);
        $table = '';
        foreach ($blobs as $blob) {
            $table .= pack('V', $offset);
            $offset += strlen($blob);
        }
        $cluster = "\x01" . $table . pack('V', $offset) . implode('', $blobs);

        $mimeList = implode("\0", array_keys($mimes)) . "\0\0";
        $pos = 80 + strlen($mimeList);
        $direntOffsets = [];
        $direntArea = '';
        foreach ($dirents as $dirent) {
            $direntOffsets[] = $pos + strlen($direntArea);
            $direntArea .= $dirent;
        }
        $clusterPos = $pos + strlen($direntArea);
        $dirPtrPos = $clusterPos + strlen($cluster);
        $clusterPtrPos = $dirPtrPos + 8 * count($dirents);
        $checksumPos = $clusterPtrPos + 8;

        $header = "ZIM\x04" . pack('vv', 6, 1) . str_repeat("\x22", 16)
            . pack('VV', count($dirents), 1)
            . pack('PPPP', $dirPtrPos, -1, $clusterPtrPos, 80)
            . pack('VV', 0xFFFFFFFF, 0xFFFFFFFF)
            . pack('P', $checksumPos);
        $body = $header . $mimeList . $direntArea . $cluster
            . implode('', array_map(static fn (int $o): string => pack('P', $o), $direntOffsets))
            . pack('P', $clusterPos);
        file_put_contents($file, $body . md5($body, true));
    }
}
