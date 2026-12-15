<?php

declare(strict_types=1);

namespace OpenZim;

use OpenZim\Reader\FreeCodeCampReader;
use OpenZim\Reader\GutenbergReader;
use OpenZim\Reader\TedReader;
use OpenZim\Reader\YouTubeReader;

/** Picks the DocumentReader for a scraper. */
final class DocumentReaders
{
    /** Scraper metadata prefixes that have a reader. */
    public const SCRAPERS = ['fcc2zim', 'youtube2zim', 'ted2zim', 'papers2zim'];

    /** The reader for $scraper (Scraper metadata), or null for HTML-article scrapers. */
    public static function forScraper(string $scraper, ?string $language = null): ?DocumentReader
    {
        $scraper = strtolower($scraper);
        return match (true) {
            str_starts_with($scraper, 'fcc2zim') => new FreeCodeCampReader(),
            str_starts_with($scraper, 'youtube2zim') => new YouTubeReader($language),
            str_starts_with($scraper, 'ted2zim') => new TedReader($language),
            str_starts_with($scraper, 'papers2zim') => new GutenbergReader(),
            default => null,
        };
    }
}
