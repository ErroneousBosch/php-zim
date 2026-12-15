<?php

declare(strict_types=1);

namespace OpenZim\Reader;

use Dom\HTMLDocument;
use OpenZim\Dirent;
use OpenZim\Document;
use OpenZim\DocumentReader;
use OpenZim\Languages;
use OpenZim\Vtt;
use OpenZim\ZimArchive;

/**
 * ted2zim: each talk is a top-level HTML page repeating its title and
 * description in every language (p.title.lang-xx), with <track> elements
 * pointing at videos/<id>/subs/subs_<lang>.vtt. A document is the
 * default-language title, speaker and description, then the transcript in
 * the preferred language.
 */
final class TedReader implements DocumentReader
{
    public function __construct(private readonly ?string $language = null)
    {
    }

    public function entries(ZimArchive $zim): iterable
    {
        foreach ($zim->entriesWithPrefix('') as $index => $entry) {
            // talk pages sit at the top level; assets live under videos/, assets/, ...
            if (!$entry->isRedirect && $entry->mimeType === 'text/html' && !str_contains($entry->path, '/')) {
                yield $index => $entry;
            }
        }
    }

    public function document(ZimArchive $zim, Dirent $entry): ?Document
    {
        $doc = HTMLDocument::createFromString($zim->getContent($entry->index), LIBXML_NOERROR, 'UTF-8');
        $title = self::text($doc->querySelector('p.title.lang-default'));
        $tracks = [];
        foreach ($doc->querySelectorAll('track[srclang][src]') as $track) {
            $tracks[(string) $track->getAttribute('srclang')] = (string) $track->getAttribute('src');
        }
        if ($title === '' || ($tracks === [] && $doc->querySelector('video, source') === null)) {
            return null; // not a talk page (the index, ...)
        }

        $html = '';
        $speaker = self::text($doc->querySelector('#speaker'));
        if ($speaker !== '') {
            $html .= '<p>Speaker: ' . self::escape($speaker) . "</p>\n";
        }
        $description = self::text($doc->querySelector('p.description.lang-default'));
        if ($description !== '') {
            $html .= '<p>' . self::escape($description) . "</p>\n";
        }
        $language = null;
        $code = Languages::pick(array_keys($tracks), $this->language, $zim->getMetadata()['Language'] ?? '');
        if ($code !== null) {
            $file = $zim->findEntry(ltrim(preg_replace('~^\./~', '', $tracks[$code]) ?? '', '/'), 'C');
            $paragraphs = $file === null ? [] : Vtt::paragraphs(Vtt::cues($zim->getContent($file->index)));
            if ($paragraphs !== []) {
                $language = $code;
                $html .= "<h2>Transcript</h2>\n";
                foreach ($paragraphs as $paragraph) {
                    $html .= '<p>' . self::escape($paragraph) . "</p>\n";
                }
            }
        }
        return new Document($entry->index, $entry->path, $title, $html, language: $language);
    }

    private static function text(?\Dom\Element $element): string
    {
        return $element === null ? '' : trim(preg_replace('/\s+/u', ' ', (string) $element->textContent) ?? '');
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
