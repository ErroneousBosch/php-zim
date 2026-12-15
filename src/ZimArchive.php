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
 *
 * @phpstan-type Header array{
 *     major: int, minor: int, uuid: string, articleCount: int, clusterCount: int,
 *     dirPtrPos: int, titleIdxPos: int, clusterPtrPos: int, mimeListPos: int,
 *     mainEntry: int, layoutEntry: int, checksumPos: int
 * }
 */
final class ZimArchive
{
    public const MIME_REDIRECT = 0xFFFF;
    public const MIME_LINKTARGET = 0xFFFE;
    public const MIME_DELETED = 0xFFFD;
    /** mainEntry/layoutEntry value meaning "none". */
    public const NO_ENTRY = 0xFFFFFFFF;

    /** Initial read size for a directory entry; grown when path+title are longer. */
    private const DIRENT_CHUNK = 512;
    /** Directory pointers per on-demand page (8 KiB). */
    private const POINTER_PAGE = 1024;

    /** @var resource */
    private $handle;
    private int $size;

    /** @var Header */
    private array $header;
    private ?HtmlConverter $htmlConverter = null;
    /** @var array<string, string>|null */
    private ?array $metadata = null;
    /** Sorted packed redirect index for getAliases(); built on first use. */
    private ?string $aliasIndex = null;
    /** @var string[] */
    private array $mimeTypes = [];
    /** Readable directory pointers (articleCount, capped by the file size). */
    private int $entryCount;
    /** @var int[] one page of directory pointers, read on demand; see dirPointer() */
    private array $dirPointerPage = [];
    private int $dirPointerPageNo = -1;
    /** @var int[] byte offsets of clusters */
    private array $clusterPointers = [];
    /**
     * Most recently used decompressed clusters, oldest first (LRU).
     *
     * @var array<int, array{0: bool, 1: string}> clusterNum => [extendedOffsets, raw]
     */
    private array $clusterCache = [];
    /** Decompressed bytes currently held in $clusterCache. */
    private int $clusterCacheUsed = 0;
    /** @var int[]|null sorted offsets where some file section starts; see sectionEndAfter() */
    private ?array $sectionStarts = null;

    /** Default memory budget for decompressed clusters (bytes). */
    public const DEFAULT_CLUSTER_CACHE_BYTES = 64 * 1024 * 1024;

    private function __construct(
        private readonly string $path,
        private readonly int $clusterCacheBytes,
    ) {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open ZIM file: $path");
        }
        $this->handle = $handle;
        $this->size = (int) filesize($path);
        $this->parseHeader();
        $this->mimeTypes = $this->parseMimeTypes();
        $this->entryCount = $this->readablePointers($this->header['dirPtrPos'], $this->header['articleCount']);
        $this->clusterPointers = $this->parsePointerList($this->header['clusterPtrPos'], $this->header['clusterCount']);
    }

    /**
     * @param int $clusterCacheBytes memory budget for decompressed clusters
     *                               (LRU). The most recent cluster is always
     *                               kept, even when larger than the budget, so
     *                               peak use is budget + largest cluster.
     *                               0 disables caching.
     */
    public static function open(string $path, int $clusterCacheBytes = self::DEFAULT_CLUSTER_CACHE_BYTES): self
    {
        if ($clusterCacheBytes < 0) {
            throw new \InvalidArgumentException('clusterCacheBytes must be >= 0');
        }
        return new self($path, $clusterCacheBytes);
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    // ------------------------------------------------------------------ info

    /**
     * Raw header fields; offsets are -1 when unset (e.g. titleIdxPos).
     *
     * @return Header
     */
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
        return $this->entryCount;
    }

    public function getMainEntry(): ?Dirent
    {
        $index = $this->header['mainEntry'];
        return $index < $this->entryCount ? $this->getEntry($index) : null;
    }

    /** @return \Generator<int, Dirent> */
    public function entries(): \Generator
    {
        for ($index = 0; $index < $this->entryCount; $index++) {
            yield $this->getEntry($index);
        }
    }

    /**
     * Binary search over the directory pointer list, which the format keeps
     * sorted by namespace then path (bytewise). O(log n) dirent reads.
     */
    public function findEntry(string $path, string $namespace): ?Dirent
    {
        $key = $namespace . $path;
        $lo = 0;
        $hi = $this->entryCount - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $entry = $this->getEntry($mid);
            $cmp = strcmp($entry->namespace . $entry->path, $key);
            if ($cmp === 0) {
                return $entry;
            }
            if ($cmp < 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        return null;
    }

    /**
     * Archive metadata from the M namespace (Title, Name, Language, Date,
     * Creator, Publisher, Source, Description, Flavour, Tags, Scraper, ...),
     * keyed by name in path order. Only text items are included; binary ones
     * such as Illustration_48x48@1 are available through getMetadataItem().
     * Read once, then cached.
     *
     * @return array<string, string>
     */
    public function getMetadata(): array
    {
        if ($this->metadata !== null) {
            return $this->metadata;
        }
        $metadata = [];
        for ($index = $this->lowerBound('M'); $index < $this->entryCount; $index++) {
            $entry = $this->getEntry($index);
            if ($entry->namespace !== 'M') {
                break;
            }
            $target = $entry->isRedirect ? $this->followRedirects($entry) : $entry;
            if ($target->clusterNum !== null && $target->blobNum !== null
                && str_starts_with($target->mimeType, 'text/')) {
                $metadata[$entry->path] = $this->getBlob($target->clusterNum, $target->blobNum);
            }
        }
        return $this->metadata = $metadata;
    }

    /**
     * One metadata item's raw content, text or binary (e.g.
     * 'Illustration_48x48@1' is a PNG); null when absent or contentless.
     */
    public function getMetadataItem(string $name): ?string
    {
        $entry = $this->findEntry($name, 'M');
        if ($entry === null) {
            return null;
        }
        $target = $entry->isRedirect ? $this->followRedirects($entry) : $entry;
        if ($target->clusterNum === null || $target->blobNum === null) {
            return null;
        }
        return $this->getBlob($target->clusterNum, $target->blobNum);
    }

    /**
     * Content articles: non-redirect HTML entries in the content namespace
     * (C, or A in archives older than format 6.1), keyed by entry index.
     * Scans only the content namespace's slice of the pointer list.
     *
     * $frontOnly keeps only front articles, the pages a reader would open
     * directly, as listed in X/listing/titleOrdered/v1; the writer
     * decides what counts (sotoki, for instance, lists each tag's first
     * page but not its later pages). Archives without that
     * listing (all format-5 ones) yield every article.
     *
     * $clusterOrder yields in cluster order instead of path order, so a full
     * pass decompresses each cluster at most once whatever the cache size.
     * How much that saves depends on the writer's layout: sotoki stores
     * articles roughly in path order, so on the DIY StackExchange archive a
     * full pass was only ~8% faster.
     *
     * $include and $exclude are PCRE patterns (with delimiters) matched
     * against the entry path: an article must match $include and must not
     * match $exclude.
     *
     * $contentOnly drops what is not worth indexing: pages outside the
     * scraper's content paths (sotoki: questions only, not user profiles,
     * tag listings or about pages; see CONTENT_PATHS) and meta-refresh stub
     * pages, which only forward elsewhere (mwoffliner soft redirects, the
     * shells of JavaScript-app scrapers). Stubs are found by reading the
     * page, after ordering, so $clusterOrder still pays off.
     *
     * All filters combine: every one given must pass.
     *
     * $resumeAfter continues an interrupted run: pass the index of the last
     * article you finished, with the same other arguments, and iteration
     * picks up right after it in the same order (path or cluster order).
     *
     * $shard and $shards split the work between processes: shard k of n
     * gets the articles whose cluster number modulo n is k. Every article
     * lands in exactly one shard and no cluster is decompressed by two
     * shards. Each shard resumes on its own.
     *
     * @return \Generator<int, Dirent>
     */
    public function articles(
        bool $frontOnly = false,
        bool $clusterOrder = false,
        ?string $include = null,
        ?string $exclude = null,
        bool $contentOnly = false,
        ?int $resumeAfter = null,
        int $shard = 0,
        int $shards = 1,
    ): \Generator {
        $resume = $this->iterationStart($resumeAfter, $clusterOrder, $shard, $shards);
        $patterns = self::pathPatterns($include, $exclude);
        if ($contentOnly) {
            $scraper = strtolower($this->getMetadata()['Scraper'] ?? '');
            foreach (self::CONTENT_PATHS as $prefix => $pattern) {
                if (str_starts_with($scraper, $prefix)) {
                    $patterns[] = [$pattern, true];
                }
            }
        }
        return $this->articleStream($frontOnly, $clusterOrder, $patterns, $contentOnly, $resume, $shard, $shards);
    }

    /**
     * Checks shard arguments and turns $resumeAfter into a position in the
     * iteration order: [cluster, index] in cluster order, [0, index] in
     * path order; null to start from the beginning.
     *
     * @return array{int, int}|null
     */
    private function iterationStart(?int $resumeAfter, bool $clusterOrder, int $shard, int $shards): ?array
    {
        if ($shards < 1 || $shard < 0 || $shard >= $shards) {
            throw new \InvalidArgumentException("Shard $shard of $shards is out of range (need 0 <= shard < shards)");
        }
        if ($resumeAfter === null) {
            return null;
        }
        if ($resumeAfter < 0 || $resumeAfter >= $this->entryCount) {
            throw new \InvalidArgumentException("resumeAfter $resumeAfter is not an entry index");
        }
        $last = $this->getEntry($resumeAfter);
        if ($last->clusterNum === null) {
            throw new \InvalidArgumentException("resumeAfter $resumeAfter ('{$last->path}') is not an article");
        }
        return [$clusterOrder ? $last->clusterNum : 0, $resumeAfter];
    }

    /**
     * @return list<array{string, bool}> [pattern, must match]
     */
    private static function pathPatterns(?string $include, ?string $exclude): array
    {
        $patterns = [];
        foreach ([[$include, true, 'include'], [$exclude, false, 'exclude']] as [$pattern, $mustMatch, $name]) {
            if ($pattern === null) {
                continue;
            }
            if (@preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException("Invalid $name pattern: $pattern");
            }
            $patterns[] = [$pattern, $mustMatch];
        }
        return $patterns;
    }

    /**
     * Entries whose path starts with $prefix, in path order, found by
     * binary search (only the matching slice is read). The namespace
     * defaults to the content namespace (C, or A before format 6.1).
     *
     * @return \Generator<int, Dirent>
     */
    public function entriesWithPrefix(string $prefix, ?string $namespace = null): \Generator
    {
        $namespace ??= $this->usesNewNamespaceScheme() ? 'C' : 'A';
        for ($index = $this->lowerBound($namespace . $prefix); $index < $this->entryCount; $index++) {
            $entry = $this->getEntry($index);
            if ($entry->namespace !== $namespace || !str_starts_with($entry->path, $prefix)) {
                return;
            }
            yield $index => $entry;
        }
    }

    /**
     * Text documents for indexing, whatever the scraper stored them as,
     * keyed by source entry index. Scrapers whose text is not in HTML
     * articles get a reader (see DocumentReaders): fcc2zim (lesson
     * Markdown), youtube2zim (descriptions, chapters, transcripts), ted2zim
     * (talk pages with transcripts) and papers2zim (Gutenberg books). For
     * everything else this is articles(frontOnly: true, contentOnly: true)
     * with getCleanHtml(), and $all turns that filtering off.
     *
     * $clusterOrder, $include/$exclude (on the source path), $resumeAfter
     * and $shard/$shards work as in articles(). $language picks transcript
     * languages (ISO 639-1 or -3); by default the archive's Language, then
     * English.
     *
     * @return \Generator<int, Document>
     */
    public function documents(
        bool $clusterOrder = false,
        ?string $include = null,
        ?string $exclude = null,
        bool $all = false,
        ?int $resumeAfter = null,
        int $shard = 0,
        int $shards = 1,
        ?string $language = null,
    ): \Generator {
        $reader = DocumentReaders::forScraper($this->getMetadata()['Scraper'] ?? '', $language);
        if ($reader === null) {
            return $this->htmlDocuments($this->articles(
                frontOnly: !$all,
                clusterOrder: $clusterOrder,
                include: $include,
                exclude: $exclude,
                contentOnly: !$all,
                resumeAfter: $resumeAfter,
                shard: $shard,
                shards: $shards,
            ));
        }
        $resume = $this->iterationStart($resumeAfter, $clusterOrder, $shard, $shards);
        return $this->readerDocuments($reader, self::pathPatterns($include, $exclude), $clusterOrder, $resume, $shard, $shards);
    }

    /**
     * @param \Generator<int, Dirent> $articles
     * @return \Generator<int, Document>
     */
    private function htmlDocuments(\Generator $articles): \Generator
    {
        foreach ($articles as $index => $entry) {
            yield $index => new Document($index, $entry->path, $entry->title, $this->getCleanHtml($index), $this->getSourceUrl($index));
        }
    }

    /**
     * @param list<array{string, bool}> $patterns
     * @param array{int, int}|null $resume
     * @return \Generator<int, Document>
     */
    private function readerDocuments(DocumentReader $reader, array $patterns, bool $clusterOrder, ?array $resume, int $shard, int $shards): \Generator
    {
        $candidates = (function () use ($reader, $patterns, $clusterOrder, $resume, $shard, $shards): \Generator {
            foreach ($reader->entries($this) as $index => $entry) {
                if ($entry->clusterNum === null) {
                    continue;
                }
                if ($shards > 1 && $entry->clusterNum % $shards !== $shard) {
                    continue;
                }
                if ($resume !== null && ($clusterOrder
                    ? $entry->clusterNum < $resume[0] || ($entry->clusterNum === $resume[0] && $index <= $resume[1])
                    : $index <= $resume[1])) {
                    continue;
                }
                foreach ($patterns as [$pattern, $mustMatch]) {
                    if ((preg_match($pattern, $entry->path) === 1) !== $mustMatch) {
                        continue 2;
                    }
                }
                yield $index => $entry;
            }
        })();
        foreach ($clusterOrder ? $this->inClusterOrder($candidates) : $candidates as $index => $entry) {
            $document = $reader->document($this, $entry);
            if ($document !== null) {
                yield $index => $document;
            }
        }
    }

    /**
     * A document's chunks (see getChunks()). Ids are scoped by archive key
     * and document path, so an HTML article's chunks match getChunks().
     *
     * @return list<Chunk>
     */
    public function getDocumentChunks(Document $document, int $maxChars = 2000, int $overlapChars = 0, bool $images = true): array
    {
        return Chunker::chunk($document->html, $maxChars, $overlapChars, $this->getArchiveKey() . "\0" . $document->path, $images);
    }

    /**
     * Per-scraper path patterns for articles(contentOnly: true), keyed by
     * Scraper metadata prefix.
     */
    public const CONTENT_PATHS = [
        'sotoki' => '~^questions/\d+/~',
    ];

    /**
     * @param list<array{string, bool}> $patterns [pattern, must match]
     * @param array{int, int}|null $resume [cluster (0 in path order), index] of the last finished article
     * @return \Generator<int, Dirent>
     */
    private function articleStream(
        bool $frontOnly,
        bool $clusterOrder,
        array $patterns,
        bool $skipStubs,
        ?array $resume,
        int $shard,
        int $shards,
    ): \Generator {
        // the namespace's entries span [lowerBound(ns), lowerBound(next letter))
        [$first, $end] = $this->usesNewNamespaceScheme()
            ? [$this->lowerBound('C'), $this->lowerBound('D')]
            : [$this->lowerBound('A'), $this->lowerBound('B')];
        $front = $frontOnly ? $this->frontArticleMap() : null;
        if ($resume !== null && !$clusterOrder) {
            // path order follows the index: start right after the last one
            $first = max($first, $resume[1] + 1);
        }

        $articles = (function () use ($first, $end, $front, $patterns, $resume, $clusterOrder, $shard, $shards): \Generator {
            for ($index = $first; $index < $end; $index++) {
                if ($front !== null && $front[$index] === "\0") {
                    continue;
                }
                $entry = $this->getEntry($index);
                if ($entry->isRedirect || $entry->clusterNum === null
                    || !in_array($entry->mimeType, self::HTML_MIMES, true)) {
                    continue;
                }
                if ($shards > 1 && $entry->clusterNum % $shards !== $shard) {
                    continue;
                }
                if ($resume !== null && $clusterOrder
                    && ($entry->clusterNum < $resume[0] || ($entry->clusterNum === $resume[0] && $index <= $resume[1]))) {
                    continue;
                }
                foreach ($patterns as [$pattern, $mustMatch]) {
                    if ((preg_match($pattern, $entry->path) === 1) !== $mustMatch) {
                        continue 2;
                    }
                }
                yield $index => $entry;
            }
        })();
        foreach ($clusterOrder ? $this->inClusterOrder($articles) : $articles as $index => $entry) {
            if ($skipStubs && $entry->clusterNum !== null && $entry->blobNum !== null
                && self::isRefreshStub($this->getBlob($entry->clusterNum, $entry->blobNum))) {
                continue;
            }
            yield $index => $entry;
        }
    }

    /** A small page whose job is a <meta http-equiv="refresh"> forward. */
    private static function isRefreshStub(string $html): bool
    {
        return strlen($html) < 4096
            && preg_match('~<meta\b[^>]*\bhttp-equiv\s*=\s*["\']?refresh~i', $html) === 1;
    }

    /**
     * One byte per entry index, "\1" for entries listed in
     * X/listing/titleOrdered/v1 and "\0" otherwise; null when the archive
     * has no such listing. Out-of-range ids are ignored.
     */
    private function frontArticleMap(): ?string
    {
        $listing = $this->findEntry('listing/titleOrdered/v1', 'X');
        if ($listing === null || $listing->clusterNum === null || $listing->blobNum === null) {
            return null;
        }
        $ids = $this->getBlob($listing->clusterNum, $listing->blobNum);
        $map = str_repeat("\0", $this->entryCount);
        $count = intdiv(strlen($ids), 4);
        for ($i = 0; $i < $count; $i++) {
            $id = self::unpackInt('V', substr($ids, 4 * $i, 4));
            if ($id < $this->entryCount) {
                $map[$id] = "\1";
            }
        }
        return $map;
    }

    /**
     * Index of the first entry whose namespace + path sorts at or after
     * $key (bytewise), or entryCount when none does.
     */
    private function lowerBound(string $key): int
    {
        $lo = 0;
        $hi = $this->entryCount;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            $entry = $this->getEntry($mid);
            if (strcmp($entry->namespace . $entry->path, $key) < 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return $lo;
    }

    // ---------------------------------------------------------------- content

    public function getEntry(int $index): Dirent
    {
        $offset = $this->dirPointer($index);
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

    /**
     * The entry's blob. Redirects are followed unless $resolveRedirects is
     * false, in which case a redirect throws like any other entry without
     * content (link targets, deleted entries).
     */
    public function getContent(int $index, bool $resolveRedirects = true): string
    {
        $entry = $this->getEntry($index);
        if ($entry->isRedirect) {
            if (!$resolveRedirects) {
                throw new \RuntimeException("Entry {$entry->index} ('{$entry->path}') is a redirect to entry {$entry->redirectIndex}");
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
     * getContent(). $clean converts getCleanHtml() instead of the whole
     * page.
     */
    public function getMarkdown(int $index, bool $resolveRedirects = true, bool $clean = false): string
    {
        $html = $clean ? $this->getCleanHtml($index, $resolveRedirects) : $this->getContent($index, $resolveRedirects);
        $this->htmlConverter ??= new HtmlConverter(['strip_tags' => true]);
        return $this->htmlConverter->convert($html);
    }

    /**
     * The entry's main content as an HTML fragment, without navigation,
     * reference lists and other page furniture (see HtmlCleaner; the
     * profile follows the Scraper metadata). Redirects resolve like
     * getContent().
     */
    public function getCleanHtml(int $index, bool $resolveRedirects = true): string
    {
        return HtmlCleaner::clean(
            $this->getContent($index, $resolveRedirects),
            $this->getMetadata()['Scraper'] ?? '',
        );
    }

    /**
     * The entry's content as plain text with paragraph breaks; cleaned
     * like getCleanHtml() unless $clean is false. Images with informative
     * alt text read as "[Image: <alt>]" unless $images is false (see
     * HtmlCleaner::imageText()).
     */
    public function getText(int $index, bool $resolveRedirects = true, bool $clean = true, bool $images = true): string
    {
        return HtmlCleaner::toText(
            $clean ? $this->getCleanHtml($index, $resolveRedirects) : $this->getContent($index, $resolveRedirects),
            $images,
        );
    }

    /**
     * The entry's cleaned content (getCleanHtml()) split into chunks for
     * embedding: sections follow the headings, blocks are packed up to
     * $maxChars characters, and each chunk records its heading trail (see
     * Chunker). Chunk::withContext($entry->title) prefixes the trail.
     * Images with informative alt text count as "[Image: <alt>]" text
     * unless $images is false.
     *
     * @return list<Chunk>
     */
    public function getChunks(int $index, int $maxChars = 2000, int $overlapChars = 0, bool $resolveRedirects = true, bool $images = true): array
    {
        return Chunker::chunk(
            $this->getCleanHtml($index, $resolveRedirects),
            $maxChars,
            $overlapChars,
            $this->getArchiveKey() . "\0" . $this->getEntry($index)->path,
            $images,
        );
    }

    /**
     * A key for this archive that survives new releases: the Name
     * metadata plus Flavour (maxi and nopic builds share a Name), e.g.
     * "wikiciv_en_all/maxi". Falls back to the UUID, which changes with
     * every release, when Name is missing. Chunk ids are derived from it.
     */
    public function getArchiveKey(): string
    {
        $metadata = $this->getMetadata();
        $name = trim($metadata['Name'] ?? '');
        if ($name === '') {
            return bin2hex($this->getUuid());
        }
        $flavour = trim($metadata['Flavour'] ?? '');
        return $flavour === '' ? $name : "$name/$flavour";
    }

    /**
     * A fingerprint (xxh128, hex) of the entry's raw content, following
     * redirects; store it to tell later whether an article changed.
     */
    public function getContentHash(int $index): string
    {
        return hash('xxh128', $this->getContent($index));
    }

    /**
     * Articles that differ between $old (an earlier release of the same
     * archive) and this one, compared by path and raw content. Both
     * archives' articles() are walked side by side in path order, so
     * memory stays constant; each common article is read from both.
     *
     * Yields ['change' => 'added'|'removed'|'changed', 'path' => string,
     * 'index' => entry index here or null, 'oldIndex' => entry index in
     * $old or null], in path order. Raw content changes when the scraper
     * changes its page template, which can mark most articles changed;
     * content-derived chunk ids keep the re-embedding to chunks whose text
     * actually changed.
     *
     * Archives whose pointer list breaks path order (validate() reports
     * 'path-order') give unreliable results.
     *
     * @return \Generator<int, array{change: 'added'|'removed'|'changed', path: string, index: int|null, oldIndex: int|null}>
     */
    public function diff(self $old, bool $frontOnly = false): \Generator
    {
        $new = $this->articles($frontOnly);
        $previous = $old->articles($frontOnly);
        while (true) {
            $n = $new->valid() ? $new->current() : null;
            $o = $previous->valid() ? $previous->current() : null;
            if ($n === null) {
                if ($o === null) {
                    return;
                }
                $cmp = 1;
            } else {
                $cmp = $o === null ? -1 : strcmp($n->path, $o->path);
            }
            if ($cmp < 0) {
                yield ['change' => 'added', 'path' => $n->path, 'index' => $n->index, 'oldIndex' => null];
                $new->next();
                continue;
            }
            if ($cmp > 0) {
                yield ['change' => 'removed', 'path' => $o->path, 'index' => null, 'oldIndex' => $o->index];
                $previous->next();
                continue;
            }
            // the same path in both
            if ($this->getContent($n->index) !== $old->getContent($o->index)) {
                yield ['change' => 'changed', 'path' => $n->path, 'index' => $n->index, 'oldIndex' => $o->index];
            }
            $new->next();
            $previous->next();
        }
    }

    /**
     * The entry's original web address, for citations; null when it cannot
     * be told reliably. Redirects are followed. In order:
     *
     * - the page's own <link rel="canonical"> (or og:url) when absolute
     *   http(s): mwoffliner writes it for every article;
     * - sotoki: https://<site>/<path>, the site being Name up to its first
     *   '_' (e.g. diy.stackexchange.com);
     * - zimit/warc2zim: https://<path>, whose first segment is the host.
     *
     * Other scrapers (devdocs, ted, youtube, freecodecamp, phet, ...) give
     * null: their paths do not map onto the original site.
     */
    public function getSourceUrl(int $index): ?string
    {
        $entry = $this->getEntry($index);
        if ($entry->isRedirect) {
            $entry = $this->followRedirects($entry);
        }
        if ($entry->clusterNum === null || $entry->blobNum === null) {
            return null;
        }
        $html = in_array($entry->mimeType, self::HTML_MIMES, true)
            ? $this->getBlob($entry->clusterNum, $entry->blobNum)
            : null;
        return SourceUrl::guess($entry->path, $html, $this->getMetadata());
    }

    /**
     * Scrapers whose redirects are not alternate names (sotoki: a/<id> and
     * q/<id> shortcuts), keyed by Scraper metadata prefix; getAliases()
     * returns [] for them.
     */
    public const ALIASLESS_SCRAPERS = ['sotoki'];

    /**
     * Alternate titles of an article: the titles of the content-namespace
     * redirects that lead to it (chains followed), e.g. "Cilantro" for
     * "Coriander". Titles that equal the article's own title or another
     * alias apart from letter case are dropped; the rest come in path
     * order. Useful as synonyms in a chunk's metadata, or embedded as short
     * records of their own, for queries that use another name.
     *
     * The first call scans the content namespace once and keeps a sorted
     * redirect index of 8 bytes per redirect (about 80 MB for ten million;
     * the build briefly needs about twice that). Building took 6.4 s for
     * 244k redirects (~26 µs each, so minutes for a full Wikipedia); later
     * calls are binary searches (~0.06 ms).
     *
     * @return list<string>
     */
    public function getAliases(int $index): array
    {
        $entry = $this->getEntry($index);
        if ($entry->isRedirect) {
            $entry = $this->followRedirects($entry);
        }
        $this->aliasIndex ??= $this->buildAliasIndex();
        $pairs = $this->aliasIndex;
        $count = intdiv(strlen($pairs), 8);

        // lower bound of target << 32 in the sorted (target << 32 | redirect) keys
        $lo = 0;
        $hi = $count;
        $key = $entry->index << 32;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if (self::unpackInt('J', substr($pairs, 8 * $mid, 8)) < $key) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        $seen = [mb_strtolower($entry->title) => true];
        $aliases = [];
        for ($i = $lo; $i < $count; $i++) {
            $pair = self::unpackInt('J', substr($pairs, 8 * $i, 8));
            if ($pair >> 32 !== $entry->index) {
                break;
            }
            $title = $this->getEntry($pair & 0xFFFFFFFF)->title;
            $folded = mb_strtolower($title);
            if (!isset($seen[$folded])) {
                $seen[$folded] = true;
                $aliases[] = $title;
            }
        }
        return $aliases;
    }

    /** Sorted big-endian u64 keys (final target << 32 | redirect index), packed. */
    private function buildAliasIndex(): string
    {
        $scraper = strtolower($this->getMetadata()['Scraper'] ?? '');
        foreach (self::ALIASLESS_SCRAPERS as $prefix) {
            if (str_starts_with($scraper, $prefix)) {
                return '';
            }
        }
        [$first, $end] = $this->usesNewNamespaceScheme()
            ? [$this->lowerBound('C'), $this->lowerBound('D')]
            : [$this->lowerBound('A'), $this->lowerBound('B')];
        $keys = [];
        for ($index = $first; $index < $end; $index++) {
            $entry = $this->getEntry($index);
            if (!$entry->isRedirect) {
                continue;
            }
            try {
                $target = $this->followRedirects($entry);
            } catch (\RuntimeException) {
                continue; // loops and dangling redirects name nothing
            }
            if ($target->namespace === $entry->namespace && $target->clusterNum !== null) {
                $keys[] = ($target->index << 32) | $index;
            }
        }
        sort($keys, SORT_NUMERIC);
        $packed = '';
        foreach (array_chunk($keys, 8192) as $chunk) {
            $packed .= pack('J*', ...$chunk);
        }
        return $packed;
    }

    /**
     * The entry's outbound <a href> links, for link graphs (GraphRAG,
     * neighbour expansion, link-count weighting). With $clean (the default)
     * only links in the main content count (getCleanHtml(): no navigation,
     * navboxes, footers or reference lists); false scans the whole page.
     *
     * Internal links resolve like getReferences() (relative to the entry's
     * directory, retried percent-decoded) and redirects are followed, so
     * 'index' is the final entry. External http(s) links have index null.
     * Links to a fragment of the page itself, and mailto:, javascript: and
     * similar, are skipped. One item per target (first occurrence wins):
     *
     * ['href' => as written, 'index' => final entry index or null, 'path' =>
     * its path or null, 'title' => its title or null, 'text' => anchor
     * text, 'fragment' => '#...' or '']
     *
     * @return list<array{href: string, index: int|null, path: string|null, title: string|null, text: string, fragment: string}>
     */
    public function getLinks(int $index, bool $clean = true): array
    {
        $entry = $this->getEntry($index);
        if ($entry->isRedirect) {
            $entry = $this->followRedirects($entry);
        }
        if (!in_array($entry->mimeType, self::HTML_MIMES, true)
            || $entry->clusterNum === null || $entry->blobNum === null) {
            return [];
        }
        $html = $clean
            ? HtmlCleaner::clean($this->getBlob($entry->clusterNum, $entry->blobNum), $this->getMetadata()['Scraper'] ?? '')
            : $this->getBlob($entry->clusterNum, $entry->blobNum);
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8');

        $slash = strrpos($entry->path, '/');
        $base = $slash === false ? '' : substr($entry->path, 0, $slash);
        $links = [];
        $seen = [];
        foreach ($doc->querySelectorAll('a[href]') as $anchor) {
            $href = trim((string) $anchor->getAttribute('href'));
            if ($href === '' || $href[0] === '#') {
                continue;
            }
            $hash = strpos($href, '#');
            $fragment = $hash === false ? '' : substr($href, $hash);
            $text = trim(preg_replace('/\s+/u', ' ', (string) $anchor->textContent) ?? '');

            // sotoki 3.x writes internal links as "//:None/../../questions/1/x" (a
            // None host): the rest is an ordinary relative link
            $relative = str_starts_with($href, '//:None/') ? substr($href, 8) : $href;
            $absolute = preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $relative) === 1;
            if ($absolute && preg_match('#^(https?:)?//#i', $relative) !== 1) {
                continue; // mailto:, javascript:, tel:, data:, ...
            }
            $path = $absolute ? $this->sameSitePath($relative) : self::resolveReferencePath($base, $relative);
            if ($path === null) {
                if (!$absolute) {
                    continue;
                }
                $target = null;
                $key = 'u' . ($hash === false ? $href : substr($href, 0, $hash));
            } else {
                $target = $this->findResolvedPath($path, $entry->namespace);
                if ($target !== null && $target->isRedirect) {
                    try {
                        $target = $this->followRedirects($target);
                    } catch (\RuntimeException) {
                        $target = null;
                    }
                }
                if ($target !== null && $target->index === $entry->index) {
                    continue; // the page itself, e.g. with a query string
                }
                $key = $target === null ? ($absolute ? 'u' : 'p') . $path : "i{$target->index}";
            }
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $links[] = [
                'href' => $href,
                'index' => $target?->index,
                'path' => $target?->path,
                'title' => $target?->title,
                'text' => $text,
                'fragment' => $fragment,
            ];
        }
        return $links;
    }

    /**
     * The archive path an absolute URL to the archive's own site would have,
     * or null: sotoki (site from Name, e.g. diy.stackexchange.com) maps
     * https://<site>/<path> to <path>; zimit maps https://<host>/<path> to
     * <host>/<path>. Whether that entry exists is the caller's question.
     */
    private function sameSitePath(string $url): ?string
    {
        // sotoki also writes "http://<site>:None/..."
        $url = preg_replace('#^((?:https?:)?//[^/:?\#]+):None(?=[/?\#]|$)#i', '$1', $url) ?? $url;
        $parts = parse_url(str_starts_with($url, '//') ? "https:$url" : $url);
        if ($parts === false || !isset($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $path = ltrim($parts['path'] ?? '', '/');
        $metadata = $this->getMetadata();
        $scraper = strtolower($metadata['Scraper'] ?? '');
        if (str_starts_with($scraper, 'sotoki')) {
            $site = strtolower((string) strstr($metadata['Name'] ?? '', '_', true));
            return $site !== '' && ($host === $site || $host === "www.$site") && $path !== '' ? $path : null;
        }
        if (str_contains($scraper, 'warc2zim') || str_contains($scraper, 'zimit')) {
            return "$host/$path" . (isset($parts['query']) ? '?' . $parts['query'] : '');
        }
        return null;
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
     * '', 'alt' => the <img> alt text as written ('' when absent; null for
     * other references), 'caption' => the text of the figure caption
     * (<figcaption>, MediaWiki .thumbcaption) around the <img>, or null].
     * External URLs are reported with index null. Duplicates are dropped
     * (first occurrence wins). For the alt text worth indexing, see
     * HtmlCleaner::imageText(), which getText() and getChunks() apply.
     *
     * $filter takes types or file extensions (leading dot optional,
     * case-insensitive); empty returns everything. Non-HTML or contentless
     * entries return [].
     *
     * @param string[] $filter
     * @return array<int, array{reference: string, index: int|null, mimeType: string, type: string, extension: string, alt: string|null, caption: string|null}>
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
        foreach ($this->scanReferences($html) as [$reference, $alt, $caption]) {
            $path = self::resolveReferencePath($base, $reference);
            $target = $path === null ? null : $this->findResolvedPath($path, $entry->namespace);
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
                'alt' => $alt,
                'caption' => $caption,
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
     * zimdump-style extraction of every entry that carries a blob into
     * $targetDir (created if needed), keyed by its path.
     *
     * New-namespace-scheme archives (format 6.1+) extract only the C
     * (content) namespace, at the top level, like zimdump: M metadata and
     * X indexes stay out (read them with getContent()). Older archives keep
     * content in several namespaces (A, I, -, ...), so each goes in its own
     * <namespace>/ subdirectory to avoid collisions.
     *
     * Redirects become small HTML pages that meta-refresh to their final
     * target through a relative, percent-encoded URL, byte-identical to
     * zimdump's; pass $redirects = false to skip them.
     *
     * Entries whose path collides on the filesystem (e.g. an article file
     * blocking a parent directory) are parked under _exceptions/ with '/'
     * escaped as '%2f', like zimdump. Returns the number of files written;
     * throws when a file cannot be written.
     */
    public function extract(string $targetDir, bool $redirects = true): int
    {
        if (!self::ensureDir($targetDir)) {
            throw new \RuntimeException("Cannot create target directory: $targetDir");
        }
        $newScheme = $this->usesNewNamespaceScheme();
        $written = 0;
        $outputPath = static fn (Dirent $e): string => $newScheme ? $e->path : $e->namespace . '/' . $e->path;
        foreach ($this->inClusterOrder($this->entries()) as $entry) {
            if ($newScheme && $entry->namespace !== 'C') {
                continue;
            }
            $isPage = $entry->isRedirect && $redirects;
            if (!$isPage && ($entry->clusterNum === null || $entry->isSpecial())) {
                continue;
            }
            $path = $outputPath($entry);
            $relative = self::safeRelativePath($path);
            if ($relative === null) {
                continue;
            }
            $content = $isPage
                ? self::redirectPage(self::relativeUrl($path, $outputPath($this->followRedirects($entry))))
                : $this->getContent($entry->index, false);
            $dest = $targetDir . DIRECTORY_SEPARATOR . $relative;
            // like zimdump, anything that cannot be written in place (a file
            // blocking a parent directory, a directory in the way, a path
            // ending in '/', a name the filesystem rejects) is parked
            $inPlace = !str_ends_with($path, '/') && self::ensureDir(dirname($dest)) && !is_dir($dest)
                && @file_put_contents($dest, $content) === strlen($content);
            if (!$inPlace) {
                $excDir = $targetDir . DIRECTORY_SEPARATOR . '_exceptions';
                $parked = $excDir . DIRECTORY_SEPARATOR . str_replace('/', '%2f', $path);
                if (!self::ensureDir($excDir) || @file_put_contents($parked, $content) !== strlen($content)) {
                    throw new \RuntimeException("Cannot write $path (in place or as $parked)");
                }
            }
            $written++;
        }
        return $written;
    }

    /**
     * $entries in libzim's "efficient" order, which zimdump dumps in:
     * sorted by cluster number, then by position in $entries, with
     * redirects and other contentless entries counted as cluster 0. Reading
     * in this order decompresses each cluster once instead of revisiting
     * evicted ones. Counting sort over packed u32 strings (8 bytes per
     * entry); entries are re-read on yield, so memory stays bounded.
     *
     * @param iterable<Dirent> $entries
     * @return \Generator<int, Dirent> keyed by entry index
     */
    private function inClusterOrder(iterable $entries): \Generator
    {
        $keys = '';
        $indices = '';
        $counts = [];
        foreach ($entries as $entry) {
            $key = $entry->isSpecial() ? 0 : (int) $entry->clusterNum;
            $keys .= pack('V', $key);
            $indices .= pack('V', $entry->index);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $total = intdiv(strlen($indices), 4);
        ksort($counts);
        $next = [];
        $position = 0;
        foreach ($counts as $key => $count) {
            $next[$key] = $position;
            $position += $count;
        }
        $order = str_repeat("\0", 4 * $total);
        for ($i = 0; $i < $total; $i++) {
            $at = 4 * $next[self::unpackInt('V', substr($keys, 4 * $i, 4))]++;
            for ($b = 0; $b < 4; $b++) {
                $order[$at + $b] = $indices[4 * $i + $b];
            }
        }
        unset($keys, $indices, $counts, $next);
        for ($p = 0; $p < $total; $p++) {
            $index = self::unpackInt('V', substr($order, 4 * $p, 4));
            yield $index => $this->getEntry($index);
        }
    }

    /** zimdump's redirect page, byte for byte. */
    private static function redirectPage(string $url): string
    {
        return '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" />'
            . '<meta http-equiv="refresh" content="0;url=' . $url . '" /></head><body></body></html>';
    }

    /**
     * URL of path $to relative to the directory of path $from, each segment
     * percent-encoded like zimdump: everything except A-Z a-z 0-9 - _ . ! ~ * ' ( )
     * (encodeURIComponent's set).
     */
    private static function relativeUrl(string $from, string $to): string
    {
        $fromDirs = explode('/', $from);
        array_pop($fromDirs);
        $toParts = explode('/', $to);
        $common = 0;
        while ($common < count($fromDirs) && $common < count($toParts) - 1 && $fromDirs[$common] === $toParts[$common]) {
            $common++;
        }
        $segments = array_fill(0, count($fromDirs) - $common, '..');
        foreach (array_slice($toParts, $common) as $part) {
            $segments[] = strtr(rawurlencode($part), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']);
        }
        return implode('/', $segments);
    }

    /** Format 6.1+ puts all content in namespace C (libzim 7 and later). */
    public function usesNewNamespaceScheme(): bool
    {
        return $this->header['major'] > 6
            || ($this->header['major'] === 6 && $this->header['minor'] >= 1);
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
        } else {
            // a bare list of articleCount u32 entry indices, no count prefix
            $end = $h['titleIdxPos'] + 4 * $h['articleCount'];
            $add('title-index', $inFile($h['titleIdxPos']) && $end <= $this->size, $end <= $this->size
                ? sprintf('Title index: %d entries', $h['articleCount'])
                : 'Title index table outside file');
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
            $this->entryCount === $h['articleCount'],
            sprintf('Header says %d entries, %d pointers readable', $h['articleCount'], $this->entryCount)
        );
        $bad = 0;
        $unsorted = 0;
        $previousKey = null;
        for ($i = 0; $i < $this->entryCount; $i++) {
            try {
                $entry = $this->getEntry($i);
            } catch (\Throwable) {
                $bad++;
                $previousKey = null;
                continue;
            }
            $key = $entry->namespace . $entry->path;
            if ($previousKey !== null && strcmp($previousKey, $key) >= 0) {
                $unsorted++;
            }
            $previousKey = $key;
        }
        $add('directory-entries', $bad === 0, $bad === 0
            ? sprintf('All %d entries parse', $this->entryCount)
            : "$bad entries failed to parse");
        $add('path-order', $unsorted === 0, $unsorted === 0
            ? 'Entries sorted by namespace and path (findEntry() relies on this)'
            : "$unsorted entries out of namespace/path order; findEntry() may miss them");

        $add('mime-types', $this->mimeTypes !== [], sprintf('%d MIME types', count($this->mimeTypes)), 'warning');
        if ($h['mainEntry'] === self::NO_ENTRY) {
            $add('main-entry', true, 'No main entry (optional)');
        } else {
            $add('main-entry', $h['mainEntry'] < $this->entryCount, sprintf('mainEntry = %d', $h['mainEntry']));
        }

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
                $this->mergeZimcheck($add);
            }
        }

        return $checks;
    }

    // -------------------------------------------------------------- internal

    /**
     * Runs zimcheck twice, integrity (-I) and content checks, so that the
     * outcome does not depend on the zim-tools version: since 3.4.2 a failing
     * integrity test makes an all-in-one run skip every content check.
     *
     * @param callable(string, bool, string, string=): void $add
     */
    private function mergeZimcheck(callable $add): void
    {
        $tools = sprintf(
            'zimcheck %s, libzim %s',
            ZimTools::version('zimcheck') ?? '?',
            ZimTools::libzimVersion('zimcheck') ?? '?',
        );
        foreach (['integrity' => ZimTools::ZIMCHECK_INTEGRITY, 'content' => ZimTools::ZIMCHECK_CONTENT] as $run => $flags) {
            try {
                $report = ZimTools::zimcheck($this->path, $flags);
            } catch (\RuntimeException $e) {
                $add("zimcheck.$run", false, "$tools: " . $e->getMessage(), 'warning');
                continue;
            }
            foreach ($report->findings as $finding) {
                $add('zimcheck.' . $finding['check'], false, $finding['message'], $finding['level']);
            }
            if ($report->findings !== []) {
                continue;
            }
            if ($report->passed) {
                $add("zimcheck.$run", true, "$tools: no $run issues");
                continue;
            }
            $reasons = $report->reasons();
            $message = "$tools: $run check failed" . ($reasons === [] ? ' (no details reported)' : ': ' . implode(' ', $reasons));
            $level = 'error';
            if ($run === 'integrity' && $this->header['titleIdxPos'] === -1 && $reasons !== []
                && array_filter($reasons, static fn (string $r): bool => stripos($r, 'title index') === false) === []) {
                // libzim's TITLE_INDEX check rejects archives without a header
                // title index; current writers (mwoffliner, sotoki) omit it and
                // ship X/listing/titleOrdered/v1 instead, so this is not damage
                $message .= ' (this libzim rejects archives without a header title index, which current writers omit;'
                    . ' readers use X/listing/titleOrdered/v1, and libzim 9.8.2 accepts them)';
                $level = 'warning';
            }
            $add("zimcheck.$run", false, $message, $level);
        }
    }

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
     * attributes. Each with the alt text and figure caption for <img>
     * references (null for others).
     *
     * @return list<array{string, string|null, string|null}>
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
        $xpath = new \DOMXPath($document);
        foreach ($tags as $tag => $attributes) {
            foreach ($document->getElementsByTagName($tag) as $node) {
                [$alt, $caption] = $tag === 'img' ? [$node->getAttribute('alt'), self::figureCaption($xpath, $node)] : [null, null];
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
                                $references[] = [$url, $alt, $caption];
                            }
                        }
                        continue;
                    }
                    $references[] = [$value, $alt, $caption];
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
                    $references[] = [$url, null, null];
                }
            }
        }
        return $references;
    }

    /** The caption text of the figure (<figure>, MediaWiki .thumb) around an image, or null. */
    private static function figureCaption(\DOMXPath $xpath, \DOMElement $img): ?string
    {
        $figure = $xpath->query('ancestor::*[self::figure or contains(concat(" ", normalize-space(@class), " "), " thumb ")][1]', $img);
        $figure = $figure === false ? null : $figure->item(0);
        if (!$figure instanceof \DOMElement) {
            return null;
        }
        $caption = $xpath->query('.//*[self::figcaption or contains(concat(" ", normalize-space(@class), " "), " thumbcaption ")]', $figure);
        $caption = $caption === false ? null : $caption->item(0);
        $text = !$caption instanceof \DOMElement ? '' : trim(preg_replace('/\s+/u', ' ', $caption->textContent) ?? '');
        return $text === '' ? null : $text;
    }

    /**
     * Resolves an internal reference against the entry's directory; null for
     * empty (pure #fragment) or external (scheme:// or protocol-relative)
     * references.
     */
    /**
     * The entry at a resolved reference path in $namespace. Writers disagree
     * on encoding: references may be percent-encoded (even doubly) while
     * entry paths are stored literally, or the other way round, so a miss is
     * retried once decoded.
     */
    private function findResolvedPath(string $path, string $namespace): ?Dirent
    {
        $target = $this->findEntry($path, $namespace);
        if ($target === null) {
            $decoded = urldecode($path);
            if ($decoded !== $path) {
                $target = $this->findEntry($decoded, $namespace);
            }
        }
        // a directory reference ("./", "../") resolves without its trailing
        // slash, while zimit stores site roots as "host/"
        return $target ?? $this->findEntry("$path/", $namespace);
    }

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
            // move to the most-recently-used end
            $hit = $this->clusterCache[$num];
            unset($this->clusterCache[$num]);
            return $this->clusterCache[$num] = $hit;
        }
        $start = $this->clusterPointers[$num]
            ?? throw new \OutOfBoundsException("No cluster $num");
        $end = max($start + 1, $this->sectionEndAfter($start));
        $data = $this->readAt($start, $end - $start);

        $info = ord($data[0]);
        $codec = $info & 0x0F;
        $extended = ($info & 0x10) !== 0;
        $payload = substr($data, 1);
        $cluster = [$extended, $this->inflate($payload, $codec, $extended)];
        if ($this->clusterCacheBytes === 0) {
            return $cluster;
        }
        $size = strlen($cluster[1]);
        while ($this->clusterCache !== [] && $this->clusterCacheUsed + $size > $this->clusterCacheBytes) {
            $oldest = array_key_first($this->clusterCache);
            $this->clusterCacheUsed -= strlen($this->clusterCache[$oldest][1]);
            unset($this->clusterCache[$oldest]);
        }
        $this->clusterCacheUsed += $size;
        return $this->clusterCache[$num] = $cluster;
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
            if ($this->entryCount > 0) {
                $starts[] = $this->lowestDirentOffset();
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

    /** MD5 of every byte before checksumPos (the range the format checksums). */
    private function checksum(): string
    {
        $ctx = hash_init('md5');
        $remaining = $this->header['checksumPos'];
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

    /** Number of 8-byte pointers of a $count-long list at $pos that lie inside the file. */
    private function readablePointers(int $pos, int $count): int
    {
        return $pos < 0 ? 0 : max(0, min($count, intdiv($this->size - $pos, 8)));
    }

    /** @return int[] */
    private function parsePointerList(int $pos, int $count): array
    {
        $count = $this->readablePointers($pos, $count);
        return $count === 0 ? [] : self::unpackPointers($this->readAt($pos, $count * 8));
    }

    /** @return list<int> */
    private static function unpackPointers(string $block): array
    {
        $values = unpack('P*', $block);
        return is_array($values) ? array_values(array_filter($values, 'is_int')) : [];
    }

    /** File offset of directory entry $index, read one pointer page at a time. */
    private function dirPointer(int $index): int
    {
        if ($index < 0 || $index >= $this->entryCount) {
            throw new \OutOfBoundsException("No directory entry at index $index");
        }
        $page = intdiv($index, self::POINTER_PAGE);
        if ($page !== $this->dirPointerPageNo) {
            $first = $page * self::POINTER_PAGE;
            $count = min(self::POINTER_PAGE, $this->entryCount - $first);
            $this->dirPointerPage = self::unpackPointers($this->readAt($this->header['dirPtrPos'] + $first * 8, $count * 8));
            $this->dirPointerPageNo = $page;
        }
        return $this->dirPointerPage[$index % self::POINTER_PAGE];
    }

    /** Lowest dirent offset; one sequential pass over the pointer list. */
    private function lowestDirentOffset(): int
    {
        $lowest = PHP_INT_MAX;
        for ($first = 0; $first < $this->entryCount; $first += self::POINTER_PAGE) {
            $count = min(self::POINTER_PAGE, $this->entryCount - $first);
            $page = self::unpackPointers($this->readAt($this->header['dirPtrPos'] + $first * 8, $count * 8));
            if ($page !== []) {
                $lowest = min($lowest, ...$page);
            }
        }
        return $lowest;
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
