<?php

declare(strict_types=1);

namespace OpenZim;

/**
 * Writes an archive's articles as JSON Lines, one object per chunk, for
 * embedding pipelines in any language (bin/zim2jsonl is the command-line
 * front end). Each line:
 *
 *   id          content-derived chunk UUID (Chunk::$id)
 *   archive     ZimArchive::getArchiveKey()
 *   index       entry index (resume point; see resumePoint())
 *   path, title the article
 *   url         ZimArchive::getSourceUrl(), or null
 *   language    the archive's Language metadata, or null
 *   headings    heading trail, outermost first
 *   ordinal     chunk position within the article
 *   text        the chunk text
 *   embed_text  Chunk::withContext($title): text with "Title › Heading" prefixed
 *   aliases     ZimArchive::getAliases() (when enabled), else []
 *
 * Each article's lines are written with a single fwrite(), so an
 * interrupted export ends at most with one incomplete article, which
 * resumePoint() trims.
 */
final class JsonlExporter
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly ZimArchive $zim,
        private readonly int $maxChars = 2000,
        private readonly int $overlapChars = 0,
        private readonly bool $aliases = true,
    ) {
    }

    /**
     * Writes every article's chunks to $out.
     *
     * @param iterable<int, Dirent> $articles usually ZimArchive::articles(...)
     * @param resource $out
     * @param (callable(int $articles, int $chunks, int $lastIndex): void)|null $progress
     *        called after each article
     * @return array{articles: int, chunks: int}
     */
    public function export(iterable $articles, $out, ?callable $progress = null): array
    {
        $articleCount = 0;
        $chunkCount = 0;
        foreach ($articles as $index => $entry) {
            $lines = '';
            foreach ($this->records($index, $entry) as $record) {
                $lines .= json_encode($record, self::JSON_FLAGS) . "\n";
                $chunkCount++;
            }
            if ($lines !== '' && fwrite($out, $lines) !== strlen($lines)) {
                throw new \RuntimeException("Writing the chunks of entry $index failed");
            }
            $articleCount++;
            if ($progress !== null) {
                $progress($articleCount, $chunkCount, $index);
            }
        }
        return ['articles' => $articleCount, 'chunks' => $chunkCount];
    }

    /**
     * The JSON records (as arrays) for one article.
     *
     * @return list<array{id: string, archive: string, index: int, path: string, title: string, url: string|null, language: string|null, headings: list<string>, ordinal: int, text: string, embed_text: string, aliases: list<string>}>
     */
    public function records(int $index, Dirent $entry): array
    {
        $archive = $this->zim->getArchiveKey();
        $language = $this->zim->getMetadata()['Language'] ?? null;
        $url = $this->zim->getSourceUrl($index);
        $aliases = $this->aliases ? $this->zim->getAliases($index) : [];
        $records = [];
        foreach ($this->zim->getChunks($index, $this->maxChars, $this->overlapChars) as $chunk) {
            $records[] = [
                'id' => $chunk->id,
                'archive' => $archive,
                'index' => $index,
                'path' => $entry->path,
                'title' => $entry->title,
                'url' => $url,
                'language' => $language,
                'headings' => $chunk->headings,
                'ordinal' => $chunk->ordinal,
                'text' => $chunk->text,
                'embed_text' => $chunk->withContext($entry->title),
                'aliases' => $aliases,
            ];
        }
        return $records;
    }

    /**
     * Prepares $file for resuming an interrupted export: drops a partial
     * last line and every line of the last article (it may be incomplete),
     * then returns the index of the article before it, which is complete;
     * pass it to ZimArchive::articles(resumeAfter: ...) with the arguments
     * of the original run and append to the file. Null when nothing
     * complete remains (start over); the file is truncated accordingly.
     */
    public static function resumePoint(string $file): ?int
    {
        $handle = fopen($file, 'r+b');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open $file");
        }
        try {
            $stat = fstat($handle);
            if ($stat === false) {
                throw new \RuntimeException("Cannot stat $file");
            }
            $size = $stat['size'];
            // read backwards in growing windows until the tail holds two
            // distinct article indexes (or the whole file)
            $window = 65536;
            while (true) {
                $start = max(0, $size - $window);
                fseek($handle, $start);
                $tail = (string) stream_get_contents($handle);
                $lines = explode("\n", $tail);
                // the first line may be cut by the window, the last is '' or partial
                $partial = array_pop($lines);
                if ($start > 0) {
                    array_shift($lines);
                }
                $truncateAt = $size - strlen((string) $partial);

                $lastIndex = null;
                $resume = null;
                for ($i = count($lines) - 1; $i >= 0; $i--) {
                    $index = self::lineIndex($lines[$i]);
                    $lastIndex ??= $index;
                    if ($index !== $lastIndex) {
                        $resume = $index;
                        break;
                    }
                    $truncateAt -= strlen($lines[$i]) + 1;
                }
                if ($resume !== null || $start === 0) {
                    // lines are only ever subtracted from the end, so this stays >= 0
                    ftruncate($handle, max(0, $truncateAt));
                    return $resume;
                }
                $window *= 4;
            }
        } finally {
            fclose($handle);
        }
    }

    private static function lineIndex(string $line): int
    {
        $record = json_decode($line, true);
        if (!is_array($record) || !is_int($record['index'] ?? null)) {
            throw new \RuntimeException('Not an export line: ' . substr($line, 0, 80));
        }
        return $record['index'];
    }
}
