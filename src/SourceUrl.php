<?php

declare(strict_types=1);

namespace OpenZim;

/**
 * Works out an entry's original web address from its page and the
 * archive metadata (see ZimArchive::getSourceUrl()).
 */
final class SourceUrl
{
    /**
     * @param string $path entry path (no namespace)
     * @param string|null $html the entry's HTML, or null for other content
     * @param array<string, string> $metadata archive metadata (Scraper, Name, ...)
     */
    public static function guess(string $path, ?string $html, array $metadata): ?string
    {
        if ($html !== null) {
            $url = self::canonical($html);
            if ($url !== null) {
                return $url;
            }
        }
        $scraper = strtolower($metadata['Scraper'] ?? '');
        if (str_starts_with($scraper, 'sotoki')) {
            $site = strstr($metadata['Name'] ?? '', '_', true);
            return $site !== false && str_contains($site, '.') ? "https://$site/" . self::encodePath($path) : null;
        }
        if (str_contains($scraper, 'warc2zim') || str_contains($scraper, 'zimit')) {
            // zimit stores the host and a slash even for a site root ("example.com/")
            $host = strstr($path, '/', true);
            return $host !== false && preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+(:\d+)?$/i', $host) === 1
                ? 'https://' . self::encodePath($path)
                : null;
        }
        return null;
    }

    /** Absolute http(s) URL from <link rel="canonical"> or <meta property="og:url"> in the head. */
    public static function canonical(string $html): ?string
    {
        $end = stripos($html, '</head>');
        $head = substr($html, 0, $end === false ? 65536 : $end);
        if (preg_match_all('/<(?:link|meta)\b[^>]*>/i', $head, $tags) === false) {
            return null;
        }
        foreach ($tags[0] as $tag) {
            if (preg_match('/\b(?:rel\s*=\s*["\']?canonical\b|property\s*=\s*["\']?og:url\b)/i', $tag) !== 1) {
                continue;
            }
            if (preg_match('/\b(?:href|content)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m) === 1) {
                $url = html_entity_decode(trim($m[1] . ($m[2] ?? '') . ($m[3] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (preg_match('~^https?://[^/\s]+~i', $url) === 1) {
                    return $url;
                }
            }
        }
        return null;
    }

    /** Percent-encodes what a URL path (with query) may not contain as is; existing escapes stay. */
    private static function encodePath(string $path): string
    {
        return preg_replace_callback(
            '~[^A-Za-z0-9\-._\~!$&\'()*+,;=:@/?%]~',
            fn (array $m): string => rawurlencode($m[0]),
            $path,
        ) ?? $path;
    }
}
