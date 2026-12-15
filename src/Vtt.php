<?php

declare(strict_types=1);

namespace OpenZim;

/** Reads WebVTT subtitle files into plain text. */
final class Vtt
{
    /**
     * The cues of a WebVTT file, in order, with markup (<c>, <i>, <00:01.000>
     * timestamps) removed and line breaks joined.
     *
     * @return list<array{start: float, end: float, text: string}>
     */
    public static function cues(string $vtt): array
    {
        $vtt = str_replace(["\r\n", "\r"], "\n", $vtt);
        $cues = [];
        foreach (preg_split('/\n{2,}/', $vtt) ?: [] as $block) {
            $lines = explode("\n", trim($block));
            foreach ($lines as $i => $line) {
                if (preg_match('/^((?:\d+:)?\d{1,2}:\d{2}[.,]\d{3})\s+-->\s+((?:\d+:)?\d{1,2}:\d{2}[.,]\d{3})/', $line, $m) !== 1) {
                    continue;
                }
                $text = implode(' ', array_slice($lines, $i + 1));
                $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
                if ($text !== '') {
                    $cues[] = ['start' => self::seconds($m[1]), 'end' => self::seconds($m[2]), 'text' => $text];
                }
                break;
            }
        }
        return $cues;
    }

    /**
     * Cue texts joined into paragraphs: consecutive repeats (common in
     * auto-generated captions) are dropped, and a paragraph ends at a
     * sentence end once it holds about $paragraphChars characters.
     *
     * @param list<array{start: float, end: float, text: string}> $cues
     * @return list<string>
     */
    public static function paragraphs(array $cues, int $paragraphChars = 600): array
    {
        $paragraphs = [];
        $current = '';
        $previous = null;
        foreach ($cues as $cue) {
            if ($cue['text'] === $previous) {
                continue;
            }
            $previous = $cue['text'];
            $current = $current === '' ? $cue['text'] : "$current {$cue['text']}";
            if (mb_strlen($current) >= $paragraphChars && preg_match('/[.!?。！？]["\')\]]?$/u', $current) === 1) {
                $paragraphs[] = $current;
                $current = '';
            }
        }
        if ($current !== '') {
            $paragraphs[] = $current;
        }
        return $paragraphs;
    }

    private static function seconds(string $timestamp): float
    {
        $parts = array_reverse(explode(':', str_replace(',', '.', $timestamp)));
        return (float) $parts[0] + 60 * (int) ($parts[1] ?? 0) + 3600 * (int) ($parts[2] ?? 0);
    }
}
