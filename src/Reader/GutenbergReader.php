<?php

declare(strict_types=1);

namespace OpenZim\Reader;

use OpenZim\Dirent;
use OpenZim\Document;
use OpenZim\DocumentReader;
use OpenZim\HtmlCleaner;
use OpenZim\ZimArchive;

/**
 * papers2zim (Project Gutenberg): the front articles are the catalogue
 * app; each book is an HTML entry named "<title>.<gutenberg id>", with
 * books/<id>.json holding title and author. A document is the book without
 * Gutenberg's licence header and footer, preceded by its author.
 */
final class GutenbergReader implements DocumentReader
{
    public function entries(ZimArchive $zim): iterable
    {
        foreach ($zim->entriesWithPrefix('') as $index => $entry) {
            if (!$entry->isRedirect && $entry->mimeType === 'text/html' && !str_contains($entry->path, '/')
                && preg_match('/\.\d+$/', $entry->path) === 1) {
                yield $index => $entry;
            }
        }
    }

    public function document(ZimArchive $zim, Dirent $entry): ?Document
    {
        $id = (string) substr((string) strrchr($entry->path, '.'), 1);
        $title = substr($entry->path, 0, -strlen($id) - 1);
        $author = '';
        $json = $zim->findEntry("books/$id.json", 'C');
        if ($json !== null) {
            $book = json_decode($zim->getContent($json->index), true);
            if (is_array($book)) {
                $title = is_string($book['title'] ?? null) ? $book['title'] : $title;
                $name = is_array($book['author'] ?? null) ? ($book['author']['displayName'] ?? null) : null;
                $author = is_string($name) ? $name : '';
            }
        }
        $body = HtmlCleaner::clean($zim->getContent($entry->index), 'papers2zim');
        if (trim(strip_tags($body)) === '') {
            return null;
        }
        $byline = $author === '' ? '' : '<p>By ' . htmlspecialchars($author, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</p>\n";
        return new Document($entry->index, $entry->path, $title, $byline . $body, "https://www.gutenberg.org/ebooks/$id");
    }
}
