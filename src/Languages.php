<?php

declare(strict_types=1);

namespace OpenZim;

/** Matches the language codes archives use (ISO 639-3) with subtitle codes (mostly ISO 639-1). */
final class Languages
{
    /** ISO 639-3 => ISO 639-1 for languages common in Kiwix archives. */
    private const ISO1 = [
        'afr' => 'af', 'amh' => 'am', 'ara' => 'ar', 'aze' => 'az', 'bel' => 'be', 'ben' => 'bn', 'bul' => 'bg',
        'cat' => 'ca', 'ces' => 'cs', 'cym' => 'cy', 'dan' => 'da', 'deu' => 'de', 'ell' => 'el', 'eng' => 'en',
        'epo' => 'eo', 'est' => 'et', 'eus' => 'eu', 'fas' => 'fa', 'fin' => 'fi', 'fra' => 'fr', 'gle' => 'ga',
        'glg' => 'gl', 'guj' => 'gu', 'hau' => 'ha', 'heb' => 'he', 'hin' => 'hi', 'hrv' => 'hr', 'hun' => 'hu',
        'hye' => 'hy', 'ind' => 'id', 'isl' => 'is', 'ita' => 'it', 'jpn' => 'ja', 'kat' => 'ka', 'kaz' => 'kk',
        'khm' => 'km', 'kor' => 'ko', 'kur' => 'ku', 'lav' => 'lv', 'lit' => 'lt', 'mal' => 'ml', 'mar' => 'mr',
        'mkd' => 'mk', 'mon' => 'mn', 'msa' => 'ms', 'mya' => 'my', 'nep' => 'ne', 'nld' => 'nl', 'nor' => 'no',
        'pan' => 'pa', 'pol' => 'pl', 'por' => 'pt', 'pus' => 'ps', 'ron' => 'ro', 'rus' => 'ru', 'sin' => 'si',
        'slk' => 'sk', 'slv' => 'sl', 'som' => 'so', 'spa' => 'es', 'sqi' => 'sq', 'srp' => 'sr', 'swa' => 'sw',
        'swe' => 'sv', 'tam' => 'ta', 'tel' => 'te', 'tgl' => 'tl', 'tha' => 'th', 'tur' => 'tr', 'ukr' => 'uk',
        'urd' => 'ur', 'uzb' => 'uz', 'vie' => 'vi', 'yor' => 'yo', 'zho' => 'zh', 'zul' => 'zu',
    ];

    /** 'eng' or 'en' or 'en-US' => 'en'; unknown 3-letter codes are returned lower-cased. */
    public static function base(string $code): string
    {
        $code = strtolower(trim($code));
        $base = (string) preg_replace('/[-_].*$/', '', $code);
        return self::ISO1[$base] ?? $base;
    }

    /**
     * The best of $available codes (e.g. subtitle languages) for a reader:
     * $preferred first, then each code in the archive's Language metadata
     * ("eng,ara,..."), then English, then the first available. Matching
     * ignores regions (pt-br matches por). Null when nothing is available.
     *
     * @param list<string> $available
     */
    public static function pick(array $available, ?string $preferred, string $archiveLanguages): ?string
    {
        if ($available === []) {
            return null;
        }
        $wanted = array_filter([$preferred, ...explode(',', $archiveLanguages), 'en'], fn ($c) => $c !== null && trim($c) !== '');
        foreach ($wanted as $code) {
            // an exact match (zh-cn) beats a base match (zh-tw)
            foreach ($available as $candidate) {
                if (strtolower($candidate) === strtolower(trim($code))) {
                    return $candidate;
                }
            }
            // then the plain language (pt) before a regional variant (pt-BR)
            $matches = array_values(array_filter($available, fn (string $c): bool => self::base($c) === self::base($code)));
            usort($matches, fn (string $x, string $y): int => (self::base($x) !== strtolower($x)) <=> (self::base($y) !== strtolower($y)));
            if ($matches !== []) {
                return $matches[0];
            }
        }
        return $available[0];
    }
}
