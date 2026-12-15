<?php

declare(strict_types=1);

namespace OpenZim\Reader;

use OpenZim\Dirent;
use OpenZim\Document;
use OpenZim\DocumentReader;
use OpenZim\Languages;
use OpenZim\Vtt;
use OpenZim\ZimArchive;

/**
 * youtube2zim: the HTML pages are app shells; each video has
 * videos/<slug>.json (title, description, chapterList, subtitleList) and
 * subtitles at <subtitlePath>/video.<code>.vtt. A document is the
 * description, then the transcript split by chapter when both exist, or
 * the chapter list when there is no transcript.
 */
final class YouTubeReader implements DocumentReader
{
    public function __construct(private readonly ?string $language = null)
    {
    }

    public function entries(ZimArchive $zim): iterable
    {
        foreach ($zim->entriesWithPrefix('videos/') as $index => $entry) {
            if (!$entry->isRedirect && preg_match('~^videos/[^/]+\.json$~', $entry->path) === 1) {
                yield $index => $entry;
            }
        }
    }

    public function document(ZimArchive $zim, Dirent $entry): ?Document
    {
        $video = json_decode($zim->getContent($entry->index), true);
        if (!is_array($video) || !is_string($video['id'] ?? null) || !is_string($video['title'] ?? null)) {
            return null;
        }
        $id = $video['id'];
        $html = '';
        $description = is_string($video['description'] ?? null) ? trim($video['description']) : '';
        foreach (preg_split('/\n\s*\n/', $description) ?: [] as $paragraph) {
            if (trim($paragraph) !== '') {
                $html .= '<p>' . nl2br(self::escape(trim($paragraph)), false) . "</p>\n";
            }
        }

        $chapters = [];
        foreach (is_array($video['chapterList'] ?? null) ? $video['chapterList'] : [] as $chapter) {
            if (is_array($chapter) && is_string($chapter['title'] ?? null) && is_numeric($chapter['startTime'] ?? null)) {
                $chapters[] = ['title' => $chapter['title'], 'start' => (float) $chapter['startTime']];
            }
        }
        [$language, $cues] = $this->transcript($zim, $video, $id);
        if ($cues !== []) {
            $html .= self::transcriptHtml($cues, $chapters);
        } elseif ($chapters !== []) {
            $html .= "<h2>Chapters</h2>\n<ul>\n";
            foreach ($chapters as $chapter) {
                $html .= '<li>' . self::clock($chapter['start']) . ' ' . self::escape($chapter['title']) . "</li>\n";
            }
            $html .= "</ul>\n";
        }
        if ($html === '') {
            return null;
        }
        return new Document($entry->index, $entry->path, $video['title'], $html, 'https://www.youtube.com/watch?v=' . rawurlencode($id), $cues === [] ? null : $language);
    }

    /**
     * @param array<mixed> $video
     * @return array{string|null, list<array{start: float, end: float, text: string}>} language and cues
     */
    private function transcript(ZimArchive $zim, array $video, string $id): array
    {
        $codes = [];
        foreach (is_array($video['subtitleList'] ?? null) ? $video['subtitleList'] : [] as $subtitle) {
            if (is_array($subtitle) && is_string($subtitle['code'] ?? null)) {
                $codes[] = $subtitle['code'];
            }
        }
        $code = Languages::pick($codes, $this->language, $zim->getMetadata()['Language'] ?? '');
        if ($code === null) {
            return [null, []];
        }
        $directory = is_string($video['subtitlePath'] ?? null) ? rtrim($video['subtitlePath'], '/') : "videos/$id";
        $file = $zim->findEntry("$directory/video.$code.vtt", 'C');
        return [$code, $file === null ? [] : Vtt::cues($zim->getContent($file->index))];
    }

    /**
     * @param list<array{start: float, end: float, text: string}> $cues
     * @param list<array{title: string, start: float}> $chapters
     */
    private static function transcriptHtml(array $cues, array $chapters): string
    {
        if ($chapters === []) {
            $chapters = [['title' => 'Transcript', 'start' => 0.0]];
        }
        usort($chapters, fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $html = '';
        foreach ($chapters as $i => $chapter) {
            $end = $chapters[$i + 1]['start'] ?? INF;
            $first = $i === 0 ? -INF : $chapter['start'];
            $inChapter = array_values(array_filter($cues, fn (array $c): bool => $c['start'] >= $first && $c['start'] < $end));
            $paragraphs = Vtt::paragraphs($inChapter);
            if ($paragraphs === []) {
                continue;
            }
            $html .= '<h2>' . self::escape($chapter['title']) . "</h2>\n";
            foreach ($paragraphs as $paragraph) {
                $html .= '<p>' . self::escape($paragraph) . "</p>\n";
            }
        }
        return $html;
    }

    private static function clock(float $seconds): string
    {
        $s = (int) $seconds;
        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
