<?php

declare(strict_types=1);

namespace OpenZim;

use League\HTMLToMarkdown\HtmlConverter;

/**
 * Read-only OpenZIM archive.
 *
 * The reader-side equivalents of ZimTools: integrity validation
 * (validate()), entry listing (entries()/getEntry()/findEntry()) and
 * content extraction (getContent()/extract()).
 *
 * Format: https://openzim.org/wiki/OpenZIM_file_format, cross-checked
 * against libzim and a real Kiwix archive. All integers little-endian.
 */
final class ZimArchive
{
    public const MIME_REDIRECT = 0xFFFF;
    public const MIME_LINKTARGET = 0xFFFE;
    public const MIME_DELETED = 0xFFFD;

    /** Initial read size for a directory entry; grown when path+title are longer. */
    private const DIRENT_CHUNK = 512;

    /** @var resource */
    private $handle;
    private int $size;

    /**
     * @var array{
     *     major: int, minor: int, uuid: string, articleCount: int, clusterCount: int,
     *     dirPtrPos: int, titleIdxPos: int, clusterPtrPos: int, mimeListPos: int,
     *     mainEntry: int, layoutEntry: int, checksumPos: int
     * }
     */
    private array $header;
    /** @var string[] */
    private array $mimeTypes = [];
    /** @var int[] byte offsets of directory entries */
    private array $dirPointers = [];
    /** @var int[] byte offsets of clusters */
    private array $clusterPointers = [];
    /** @var array<int, array{0: bool, 1: string}> clusterNum => [extendedOffsets, raw] */
    private array $clusterCache = [];
    /** @var int[]|null sorted offsets where some file section starts; see sectionEndAfter() */
    private ?array $sectionStarts = null;

    private function __construct(private readonly string $path)
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open ZIM file: $path");
        }
        $this->handle = $handle;
        $this->size = (int) filesize($path);
        $this->parseHeader();
        $this->mimeTypes = $this->parseMimeTypes();
        $this->dirPointers = $this->parsePointerList($this->header['dirPtrPos'], $this->header['articleCount']);
        $this->clusterPointers = $this->parsePointerList($this->header['clusterPtrPos'], $this->header['clusterCount']);
    }

    public static function open(string $path): self
    {
        return new self($path);
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    // ------------------------------------------------------------------ info

    /** @return array<string, mixed> */
    public function getHeader(): array
    {
        return $this->header;
    }

    public function getUuid(): string
    {
        return $this->header['uuid'];
    }

    /** Number of directory entries (articleCount from the header). */
    public function getEntryCount(): int
    {
        return count($this->dirPointers);
    }

    public function getMainEntry(): ?Dirent
    {
        $index = $this->header['mainEntry'];
        return isset($this->dirPointers[$index]) ? $this->getEntry($index) : null;
    }

    /** @return \Generator<int, Dirent> */
    public function entries(): \Generator
    {
        foreach (array_keys($this->dirPointers) as $index) {
            yield $this->getEntry($index);
        }
    }

    // shortcut: linear scan; a title index would make lookup O(1), but we do not parse one.
    public function findEntry(string $path, string $namespace): ?Dirent
    {
        foreach ($this->entries() as $entry) {
            if ($entry->path === $path && $entry->namespace === $namespace) {
                return $entry;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- content

    public function getEntry(int $index): Dirent
    {
        $offset = $this->dirPointers[$index]
            ?? throw new \OutOfBoundsException("No directory entry at index $index");
        $available = $this->size - $offset;
        if ($available < 8) {
            throw new \RuntimeException("Directory entry $index is truncated");
        }

        // Dirents are variable-length and the pointer list is sorted by path,
        // not file offset, so the next pointer says nothing about where this
        // entry ends: read a chunk and grow it until the entry is complete.
        $len = min(self::DIRENT_CHUNK, $available);
        while (true) {
            $buf = $this->readAt($offset, $len);
            $mime = self::unpackInt('v', substr($buf, 0, 2));
            $fixed = match ($mime) {
                self::MIME_REDIRECT => 12,
                self::MIME_LINKTARGET, self::MIME_DELETED => 8,
                default => 16,
            };
            $pathEnd = strlen($buf) >= $fixed ? strpos($buf, "\0", $fixed) : false;
            $titleEnd = $pathEnd === false ? false : strpos($buf, "\0", $pathEnd + 1);
            if ($titleEnd !== false && strlen($buf) >= $titleEnd + 1 + ord($buf[2])) {
                break;
            }
            if ($len === $available) {
                throw new \RuntimeException("Directory entry $index is truncated");
            }
            $len = min($len * 4, $available);
        }

        $extraLen = ord($buf[2]);
        $revision = self::unpackInt('V', substr($buf, 4, 4));
        $redirectIndex = null;
        $cluster = null;
        $blob = null;
        if ($mime === self::MIME_REDIRECT) {
            $redirectIndex = self::unpackInt('V', substr($buf, 8, 4));
        } elseif ($fixed === 16) {
            $cluster = self::unpackInt('V', substr($buf, 8, 4));
            $blob = self::unpackInt('V', substr($buf, 12, 4));
        }
        $path = substr($buf, $fixed, $pathEnd - $fixed);
        $title = substr($buf, $pathEnd + 1, $titleEnd - $pathEnd - 1);

        return new Dirent(
            index: $index,
            namespace: $buf[3],
            path: $path,
            // the spec stores an empty title when it equals the path
            title: $title === '' ? $path : $title,
            mimeType: $this->mimeTypes[$mime] ?? '',
            mimetypeId: $mime,
            isRedirect: $mime === self::MIME_REDIRECT,
            redirectIndex: $redirectIndex,
            clusterNum: $cluster,
            blobNum: $blob,
            revision: $revision,
            parameters: substr($buf, $titleEnd + 1, $extraLen),
        );
    }

    public function getContent(int $index, bool $resolveRedirects = true): string
    {
        $entry = $this->getEntry($index);
        if ($entry->isRedirect) {
            if (!$resolveRedirects) {
                return '';
            }
            $entry = $this->followRedirects($entry);
        }
        if ($entry->clusterNum === null || $entry->blobNum === null) {
            throw new \RuntimeException("Entry {$entry->index} ('{$entry->path}') carries no content");
        }
        return $this->getBlob($entry->clusterNum, $entry->blobNum);
    }

    /**
     * The entry's content converted from HTML to Markdown
     * (league/html-to-markdown). strip_tags is on so div/span scaffolding
     * common in ZIM articles does not survive; redirects resolve like
     * getContent().
     */
    public function getMarkdown(int $index, bool $resolveRedirects = true): string
    {
        $html = $this->getContent($index, $resolveRedirects);
        return (new HtmlConverter(['strip_tags' => true]))->convert($html);
    }

    /** MIME types whose content getReferences() scans for resource references. */
    private const HTML_MIMES = ['text/html', 'application/xhtml+xml'];

    /**
     * All resource references (images, CSS, scripts, media) found in an
     * entry's HTML. Internal references are resolved against the archive
     * relative to the entry's directory, like a browser resolving them
     * against its document URL; lookups stay in the entry's namespace,
     * first as written and then percent-decoded once (writers disagree on
     * encoding). References inside referenced CSS are not followed.
     *
     * Each item: ['reference' => as written, 'index' => resolved entry index
     * or null, 'mimeType' => '' when unresolved, 'type' =>
     * 'image'|'css'|'script'|'media'|'other', 'extension' => lowercase or
     * '']. External URLs are reported with index null. Duplicates are
     * dropped (first occurrence wins).
     *
     * $filter takes types or file extensions (leading dot optional,
     * case-insensitive); empty returns everything. Non-HTML or contentless
     * entries return [].
     *
     * @param string[] $filter
     * @return array<int, array{reference: string, index: int|null, mimeType: string, type: string, extension: string}>
     */
    public function getReferences(int $index, array $filter = []): array
    {
        $entry = $this->getEntry($index);
        if ($entry->isRedirect) {
            $entry = $this->followRedirects($entry);
        }
        if (!in_array($entry->mimeType, self::HTML_MIMES, true)
            || $entry->clusterNum === null || $entry->blobNum === null) {
            return [];
        }
        $html = $this->getBlob($entry->clusterNum, $entry->blobNum);

        $slash = strrpos($entry->path, '/');
        $base = $slash === false ? '' : substr($entry->path, 0, $slash);
        $filter = array_map(
            static fn (string $f): string => strtolower(ltrim($f, '.')),
            $filter,
        );

        $refs = [];
        $seen = [];
        foreach ($this->scanReferences($html) as $reference) {
            $path = self::resolveReferencePath($base, $reference);
            $target = $path === null ? null : $this->findEntry($path, $entry->namespace);
            if ($target === null && $path !== null) {
                // writers disagree on encoding: references may be percent-encoded
                // (even doubly) while entry paths are stored literally, or the
                // other way round — retry once decoded.
                $decoded = urldecode($path);
                if ($decoded !== $path) {
                    $target = $this->findEntry($decoded, $entry->namespace);
                }
            }
            $key = $target === null ? "r$reference" : "i{$target->index}";
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $extension = self::extensionOf($path ?? $reference);
            $mimeType = $target === null ? '' : $target->mimeType;
            $type = self::referenceType($mimeType, $extension);
            if ($filter !== [] && !in_array($type, $filter, true) && !in_array($extension, $filter, true)) {
                continue;
            }
            $refs[] = [
                'reference' => $reference,
                'index' => $target?->index,
                'mimeType' => $mimeType,
                'type' => $type,
                'extension' => $extension,
            ];
        }
        return $refs;
    }

    public function getBlob(int $clusterNum, int $blobNum): string
    {
        [$extended, $raw] = $this->cluster($clusterNum);
        $unit = $extended ? 8 : 4;
        $fmt = $extended ? 'P' : 'V';
        if (strlen($raw) < $unit) {
            throw new \RuntimeException("Cluster $clusterNum is empty");
        }
        $tableSize = self::unpackInt($fmt, substr($raw, 0, $unit));
        $count = intdiv($tableSize, $unit) - 1;
        if ($count < 0 || $blobNum < 0 || $blobNum >= $count) {
            throw new \RuntimeException("Cluster $clusterNum holds $count blobs, blob $blobNum requested");
        }
        $start = self::unpackInt($fmt, substr($raw, $unit * $blobNum, $unit));
        $end = self::unpackInt($fmt, substr($raw, $unit * ($blobNum + 1), $unit));
        if ($start < 0 || $end < $start || $end > strlen($raw)) {
            throw new \RuntimeException("Blob $blobNum of cluster $clusterNum is out of bounds");
        }
        return substr($raw, $start, $end - $start);
    }

    /**
     * zimdump-style extraction: writes every entry that carries a blob to
     * $targetDir (created if needed), keyed by its path. Entries whose path
     * collides on the filesystem (e.g. an article file blocking a parent
     * directory) are parked under _exceptions/ with '/' escaped as '%2f',
     * like zimdump. Returns the number of files written.
     */
    public function extract(string $targetDir): int
    {
        if (!self::ensureDir($targetDir)) {
            throw new \RuntimeException("Cannot create target directory: $targetDir");
        }
        $written = 0;
        foreach ($this->entries() as $entry) {
            if ($entry->clusterNum === null || $entry->isSpecial()) {
                continue;
            }
            $relative = self::safeRelativePath($entry->path);
            if ($relative === null) {
                continue;
            }
            $content = $this->getContent($entry->index, false);
            $dest = $targetDir . DIRECTORY_SEPARATOR . $relative;
            if (self::ensureDir(dirname($dest)) && !is_dir($dest)) {
                file_put_contents($dest, $content);
                $written++;
                continue;
            }
            $excDir = $targetDir . DIRECTORY_SEPARATOR . '_exceptions';
            if (!self::ensureDir($excDir)) {
                throw new \RuntimeException("Cannot create directory: $excDir");
            }
            file_put_contents($excDir . DIRECTORY_SEPARATOR . str_replace('/', '%2f', $entry->path), $content);
            $written++;
        }
        return $written;
    }

    /** Creates $dir (recursively); false when it exists as a file or cannot be created. */
    private static function ensureDir(string $dir): bool
    {
        return is_dir($dir)
            || (!file_exists($dir) && @mkdir($dir, 0o777, true))
            || is_dir($dir);
    }

    // ----------------------------------------------------------- validation

    /**
     * zimcheck-style integrity checks. Each result:
     * ['check' => id, 'ok' => bool, 'level' => 'error'|'warning', 'message' => string].
     * $deep decompresses every cluster and validates every blob table, and
     * when the zimcheck CLI is installed merges its findings in as
     * `zimcheck.*` (or `zimcheck`) entries.
     *
     * @return array<int, array{check: string, ok: bool, level: string, message: string}>
     */
    public function validate(bool $deep = false): array
    {
        $checks = [];
        $add = static function (string $check, bool $ok, string $message, string $level = 'error') use (&$checks): void {
            $checks[] = compact('check', 'ok', 'level', 'message');
        };
        $h = $this->header;

        $add('version', $h['major'] >= 5, sprintf('ZIM format version %d.%d', $h['major'], $h['minor']), 'warning');

        if ($h['checksumPos'] < 0 || $h['checksumPos'] + 16 > $this->size) {
            $add('checksum', false, 'Checksum position outside file');
        } else {
            $computed = $this->checksum();
            $stored = $this->readAt($h['checksumPos'], 16);
            $add('checksum', $stored === $computed, $stored === $computed
                ? 'MD5 checksum matches'
                : 'MD5 checksum mismatch (file altered or truncated)');
        }

        $inFile = fn (int $p): bool => $p >= 0 && $p < $this->size;
        foreach ([
            'dirPtrPos' => $h['dirPtrPos'],
            'clusterPtrPos' => $h['clusterPtrPos'],
            'mimeListPos' => $h['mimeListPos'],
        ] as $field => $p) {
            $add("header.$field", $inFile($p), sprintf('%s = %d', $field, $p));
        }

        if ($h['titleIdxPos'] === -1) {
            $add('title-index', true, 'No title index (optional)');
        } elseif (!$inFile($h['titleIdxPos']) || $h['titleIdxPos'] + 4 > $this->size) {
            $add('title-index', false, 'Title index table outside file');
        } else {
            $count = self::unpackInt('V', $this->readAt($h['titleIdxPos'], 4));
            $add('title-index', $h['titleIdxPos'] + 4 + $count * 8 <= $this->size, sprintf('Title index: %d entries', $count));
        }

        $add(
            'cluster-count',
            count($this->clusterPointers) === $h['clusterCount'],
            sprintf('Header says %d clusters, %d pointers readable', $h['clusterCount'], count($this->clusterPointers))
        );
        $prev = -1;
        $ordered = true;
        foreach ($this->clusterPointers as $off) {
            if ($off <= $prev || $off >= $this->size) {
                $ordered = false;
                break;
            }
            $prev = $off;
        }
        $add('cluster-pointers', $ordered, 'Cluster offsets within file and ascending');

        $add(
            'entry-count',
            count($this->dirPointers) === $h['articleCount'],
            sprintf('Header says %d entries, %d pointers readable', $h['articleCount'], count($this->dirPointers))
        );
        $bad = 0;
        foreach (array_keys($this->dirPointers) as $i) {
            try {
                $this->getEntry($i);
            } catch (\Throwable) {
                $bad++;
            }
        }
        $add('directory-entries', $bad === 0, $bad === 0
            ? sprintf('All %d entries parse', count($this->dirPointers))
            : "$bad entries failed to parse");

        $add('mime-types', $this->mimeTypes !== [], sprintf('%d MIME types', count($this->mimeTypes)), 'warning');
        $add('main-entry', isset($this->dirPointers[$h['mainEntry']]), sprintf('mainEntry = %d', $h['mainEntry']));

        if ($deep) {
            $bad = 0;
            foreach (array_keys($this->clusterPointers) as $n) {
                try {
                    $this->cluster($n);
                } catch (\Throwable) {
                    $bad++;
                }
            }
            $add('clusters-decompress', $bad === 0, $bad === 0
                ? sprintf('All %d clusters decompress with valid blob tables', count($this->clusterPointers))
                : "$bad clusters failed");

            if (ZimTools::available('zimcheck')) {
                try {
                    $report = ZimTools::zimcheck($this->path);
                } catch (\RuntimeException $e) {
                    $add('zimcheck', false, $e->getMessage(), 'warning');
                    $report = null;
                }
                if ($report !== null) {
                    $logs = $report['logs'] ?? [];
                    foreach (is_array($logs) ? $logs : [] as $log) {
                        if (!is_array($log)) {
                            continue;
                        }
                        $add(
                            'zimcheck.' . self::scalar($log['check'] ?? '?'),
                            false,
                            self::scalar($log['message'] ?? ''),
                            self::scalar($log['level'] ?? 'ERROR') === 'WARNING' ? 'warning' : 'error'
                        );
                    }
                    if ($logs === []) {
                        $add(
                            'zimcheck',
                            (bool) ($report['status'] ?? false),
                            sprintf(
                                'zimcheck %s: %s',
                                self::scalar($report['zimcheck_version'] ?? '?'),
                                ($report['status'] ?? false) ? 'no issues' : 'reported failure without logs'
                            )
                        );
                    }
                }
            }
        }

        return $checks;
    }

    // -------------------------------------------------------------- internal

    private function followRedirects(Dirent $entry): Dirent
    {
        $guard = [];
        while ($entry->isRedirect) {
            if (isset($guard[$entry->index])) {
                throw new \RuntimeException("Redirect loop at entry {$entry->index}");
            }
            $guard[$entry->index] = true;
            if ($entry->redirectIndex === null) {
                throw new \RuntimeException("Redirect entry {$entry->index} has no target index");
            }
            $entry = $this->getEntry($entry->redirectIndex);
        }
        return $entry;
    }

    /**
     * Raw reference strings from an HTML document: src/href/poster/data
     * attributes of resource-bearing tags (navigation <a href> excluded),
     * srcset candidates, and url() inside <style> blocks and style
     * attributes.
     *
     * @return string[]
     */
    private static function scanReferences(string $html): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $html);
        } finally {
            libxml_use_internal_errors($previous);
            libxml_clear_errors();
        }

        $tags = [
            'img' => ['src', 'srcset'],
            'image' => ['href'],
            'link' => ['href'],
            'script' => ['src'],
            'source' => ['src', 'srcset'],
            'video' => ['src', 'poster'],
            'audio' => ['src'],
            'embed' => ['src'],
            'object' => ['data'],
            'track' => ['src'],
            'iframe' => ['src'],
        ];
        $references = [];
        $styles = [];
        foreach ($tags as $tag => $attributes) {
            foreach ($document->getElementsByTagName($tag) as $node) {
                foreach ($attributes as $attribute) {
                    $value = $node->getAttribute($attribute);
                    if ($value === '') {
                        continue;
                    }
                    if ($attribute === 'srcset') {
                        foreach (explode(',', $value) as $candidate) {
                            $candidate = trim($candidate);
                            $space = strpos($candidate, ' ');
                            $url = $space === false ? $candidate : substr($candidate, 0, $space);
                            if ($url !== '') {
                                $references[] = $url;
                            }
                        }
                        continue;
                    }
                    $references[] = $value;
                }
            }
        }
        foreach ($document->getElementsByTagName('style') as $node) {
            $styles[] = $node->textContent;
        }
        foreach ($document->getElementsByTagName('*') as $node) {
            $style = $node->getAttribute('style');
            if ($style !== '') {
                $styles[] = $style;
            }
        }
        foreach ($styles as $css) {
            if (preg_match_all('/url\(\s*[\'"]?([^\'")\s]+)/i', $css, $matches) !== false) {
                foreach ($matches[1] as $url) {
                    $references[] = $url;
                }
            }
        }
        return $references;
    }

    /**
     * Resolves an internal reference against the entry's directory; null for
     * empty (pure #fragment) or external (scheme:// or protocol-relative)
     * references.
     */
    private static function resolveReferencePath(string $base, string $reference): ?string
    {
        $reference = preg_replace('/[?#].*$/', '', $reference) ?? $reference;
        if ($reference === '' || preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $reference) === 1) {
            return null;
        }
        $stack = $base === '' ? [] : explode('/', $base);
        foreach (explode('/', $reference) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($stack);
            } else {
                $stack[] = $part;
            }
        }
        return $stack === [] ? null : implode('/', $stack);
    }

    /** Lowercase file extension of a path or URL, without query/fragment; '' when none. */
    private static function extensionOf(string $path): string
    {
        $path = preg_replace('/[?#].*$/', '', $path) ?? $path;
        $slash = strrpos($path, '/');
        $name = strtolower($slash === false ? $path : substr($path, $slash + 1));
        $dot = strrpos($name, '.');
        return $dot === false || $dot === 0 ? '' : substr($name, $dot + 1);
    }

    private static function referenceType(string $mimeType, string $extension): string
    {
        if ($mimeType !== '') {
            return match (true) {
                str_starts_with($mimeType, 'image/') => 'image',
                $mimeType === 'text/css' => 'css',
                str_contains($mimeType, 'javascript') => 'script',
                str_starts_with($mimeType, 'video/'), str_starts_with($mimeType, 'audio/') => 'media',
                default => 'other',
            };
        }
        return match ($extension) {
            'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'avif', 'bmp', 'ico', 'tiff' => 'image',
            'css' => 'css',
            'js', 'mjs' => 'script',
            'mp4', 'webm', 'ogv', 'mov', 'avi', 'mkv', 'mp3', 'wav', 'ogg', 'oga', 'm4a', 'aac', 'flac', 'opus'
                => 'media',
            default => 'other',
        };
    }

    /** @return array{0: bool, 1: string} */
    private function cluster(int $num): array
    {
        if (isset($this->clusterCache[$num])) {
            return $this->clusterCache[$num];
        }
        $start = $this->clusterPointers[$num]
            ?? throw new \OutOfBoundsException("No cluster $num");
        $end = max($start + 1, $this->sectionEndAfter($start));
        $data = $this->readAt($start, $end - $start);

        $info = ord($data[0]);
        $codec = $info & 0x0F;
        $extended = ($info & 0x10) !== 0;
        $payload = substr($data, 1);
        $raw = $this->inflate($payload, $codec, $extended);
        return $this->clusterCache[$num] = [$extended, $raw];
    }

    /**
     * Offset of the first known section start after $offset (another
     * cluster, the dirent area, a pointer list, the MIME list, the checksum,
     * or EOF). The spec fixes no section order, so the next cluster pointer
     * alone cannot bound a cluster. Over-reading is harmless — clusters are
     * self-delimiting via their blob table — but under-reading is not.
     */
    private function sectionEndAfter(int $offset): int
    {
        if ($this->sectionStarts === null) {
            $h = $this->header;
            $starts = $this->clusterPointers;
            array_push($starts, $h['dirPtrPos'], $h['clusterPtrPos'], $h['titleIdxPos'], $h['mimeListPos'], $h['checksumPos'], $this->size);
            if ($this->dirPointers !== []) {
                $starts[] = min($this->dirPointers);
            }
            $starts = array_unique(array_filter($starts, fn (int $o): bool => $o >= 0 && $o <= $this->size));
            sort($starts);
            $this->sectionStarts = $starts;
        }
        $lo = 0;
        $hi = count($this->sectionStarts);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->sectionStarts[$mid] <= $offset) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return $this->sectionStarts[$lo] ?? $this->size;
    }

    private function inflate(string $payload, int $codec, bool $extended): string
    {
        try {
            $raw = Decompressor::decompress($payload, $codec);
            if ($this->isValidBlobTable($raw, $extended)) {
                return $raw;
            }
        } catch (\RuntimeException) {
            // retry below as raw
        }
        // shortcut: some writers emit raw payloads under a non-zero codec id;
        // accept raw data when it forms a valid blob table.
        if ($this->isValidBlobTable($payload, $extended)) {
            return $payload;
        }
        throw new \RuntimeException("Cluster payload is not valid codec $codec data");
    }

    private function isValidBlobTable(string $raw, bool $extended): bool
    {
        $unit = $extended ? 8 : 4;
        $fmt = $extended ? 'P' : 'V';
        if (strlen($raw) < 2 * $unit) {
            return false;
        }
        $tableSize = self::unpackInt($fmt, substr($raw, 0, $unit));
        if ($tableSize <= 0 || $tableSize % $unit !== 0 || $tableSize > strlen($raw)) {
            return false;
        }
        $count = intdiv($tableSize, $unit) - 1;
        $prev = 0;
        for ($k = 0; $k <= $count; $k++) {
            $off = self::unpackInt($fmt, substr($raw, $unit * $k, $unit));
            if ($off < $prev) {
                return false;
            }
            $prev = $off;
        }
        return $prev <= strlen($raw);
    }

    private function checksum(): string
    {
        $ctx = hash_init('md5');
        $remaining = $this->size - 16;
        fseek($this->handle, 0);
        while ($remaining > 0) {
            $chunk = fread($this->handle, min(1 << 20, $remaining));
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            hash_update($ctx, $chunk);
            $remaining -= strlen($chunk);
        }
        return hash_final($ctx, true);
    }

    /** @return int[] */
    private function parsePointerList(int $pos, int $count): array
    {
        $count = min($count, intdiv(max(0, $this->size - $pos), 8));
        $ptrs = [];
        for ($i = 0; $i < $count; $i++) {
            $ptrs[] = self::unpackInt('P', $this->readAt($pos + $i * 8, 8));
        }
        return $ptrs;
    }

    private function parseHeader(): void
    {
        $hdr = $this->readAt(0, 80);
        if (substr($hdr, 0, 4) !== "ZIM\x04") {
            throw new \RuntimeException('Not an OpenZIM file (bad magic)');
        }
        $this->header = [
            'major' => self::unpackInt('v', substr($hdr, 4, 2)),
            'minor' => self::unpackInt('v', substr($hdr, 6, 2)),
            'uuid' => bin2hex(substr($hdr, 8, 16)),
            'articleCount' => self::unpackInt('V', substr($hdr, 24, 4)),
            'clusterCount' => self::unpackInt('V', substr($hdr, 28, 4)),
            'dirPtrPos' => self::unpackInt('P', substr($hdr, 32, 8)),
            'titleIdxPos' => self::unpackInt('P', substr($hdr, 40, 8)),
            'clusterPtrPos' => self::unpackInt('P', substr($hdr, 48, 8)),
            'mimeListPos' => self::unpackInt('P', substr($hdr, 56, 8)),
            'mainEntry' => self::unpackInt('V', substr($hdr, 64, 4)),
            'layoutEntry' => self::unpackInt('V', substr($hdr, 68, 4)),
            'checksumPos' => self::unpackInt('P', substr($hdr, 72, 8)),
        ];
    }

    /** Unpacks one little-endian integer ('v' 16-bit, 'V' 32-bit, 'P' 64-bit). */
    private static function unpackInt(string $format, string $data): int
    {
        $values = unpack($format, $data);
        if (!is_array($values) || !isset($values[1]) || !is_int($values[1])) {
            throw new \RuntimeException("Cannot unpack '$format' from " . strlen($data) . ' bytes');
        }
        return $values[1];
    }

    /** Renders any JSON-scalar value as string; non-scalars become '?'. */
    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '?';
    }

    /** @return string[] */
    private function parseMimeTypes(): array
    {
        $pos = $this->header['mimeListPos'];
        if ($pos < 0 || $pos >= $this->size) {
            return [];
        }
        $buf = '';
        for ($p = $pos; $p < $this->size; $p += 8192) {
            $buf .= $this->readAt($p, min(8192, $this->size - $p));
            if (str_contains($buf, "\0\0")) {
                break;
            }
        }
        $types = [];
        foreach (explode("\0", $buf) as $type) {
            if ($type === '') {
                break;
            }
            $types[] = $type;
        }
        return $types;
    }

    /** Normalises an entry path for the filesystem; null when unusable/unsafe. */
    private static function safeRelativePath(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return null;
            }
            $parts[] = $part;
        }
        return $parts === [] ? null : implode(DIRECTORY_SEPARATOR, $parts);
    }

    private function readAt(int $pos, int $len): string
    {
        if ($pos < 0 || $len <= 0 || $pos + $len > $this->size) {
            throw new \RuntimeException("Read out of file bounds: pos=$pos len=$len size={$this->size}");
        }
        if (fseek($this->handle, $pos) !== 0) {
            throw new \RuntimeException("Cannot seek to offset $pos");
        }
        $data = fread($this->handle, $len);
        if (!is_string($data) || strlen($data) !== $len) {
            throw new \RuntimeException("Short read at offset $pos");
        }
        return $data;
    }
}
