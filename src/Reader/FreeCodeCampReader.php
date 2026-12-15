<?php

declare(strict_types=1);

namespace OpenZim\Reader;

use OpenZim\Dirent;
use OpenZim\Document;
use OpenZim\DocumentReader;
use OpenZim\ZimArchive;

/**
 * fcc2zim: the HTML pages are app shells; each lesson is a Markdown file
 * under content/curriculum/ with YAML front matter (title) and
 * "# --section--" parts. Prose sections are kept; tests, seed code and
 * solutions are not.
 */
final class FreeCodeCampReader implements DocumentReader
{
    /** Sections kept, with their headings. */
    private const SECTIONS = [
        'description' => 'Description',
        'instructions' => 'Instructions',
        'transcript' => 'Transcript',
        'explanation' => 'Explanation',
    ];

    public function entries(ZimArchive $zim): iterable
    {
        foreach ($zim->entriesWithPrefix('content/curriculum/') as $index => $entry) {
            if (!$entry->isRedirect && str_ends_with($entry->path, '.md')) {
                yield $index => $entry;
            }
        }
    }

    public function document(ZimArchive $zim, Dirent $entry): ?Document
    {
        $markdown = str_replace(["\r\n", "\r"], "\n", $zim->getContent($entry->index));
        $title = $entry->title;
        if (preg_match('/\A---\n(.*?)\n---\n/s', $markdown, $m) === 1) {
            $markdown = substr($markdown, strlen($m[0]));
            if (preg_match('/^title:\s*(.+)$/m', $m[1], $t) === 1) {
                $title = trim($t[1], " \t'\"");
            }
        }
        $html = '';
        // "# --name--" starts a section ("## --name--" sub-parts belong to it):
        // the split gives [before, name, body, name, body, ...]
        $parts = preg_split('/^# --([a-z-]+)--[ \t]*$/m', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $heading = self::SECTIONS[$parts[$i]] ?? null;
            if ($heading === null) {
                continue;
            }
            $body = Markdown::toHtml($parts[$i + 1]);
            if (trim(strip_tags($body)) !== '') {
                $html .= "<h2>$heading</h2>\n$body";
            }
        }
        return $html === '' ? null : new Document($entry->index, $entry->path, $title, $html);
    }
}
