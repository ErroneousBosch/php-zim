<?php

declare(strict_types=1);

namespace OpenZim;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;

/**
 * Splits (cleaned) article HTML into chunks for embedding.
 *
 * Headings h1–h6 define sections and every chunk records the headings it
 * sits under; a chunk never spans two sections. Within a section, blocks
 * (paragraphs, lists, tables, code, quotes) are packed greedily up to
 * $maxChars. A block is only split when it alone exceeds $maxChars: at
 * blank lines, then lines (table rows, list items, code lines), then
 * sentences, then words, and as a last resort mid-word. Sizes are in
 * characters, so the result does not depend on any tokenizer.
 *
 * Images with informative alt text count as "[Image: <alt>]" text (see
 * HtmlCleaner::imageText()) unless $images is false.
 *
 * $overlapChars repeats the end of the previous chunk (from a word
 * boundary) at the start of the next one in the same section, as far as
 * the budget allows; chunks never exceed $maxChars.
 *
 * Every chunk gets a content-derived id: a version-5 UUID of $scope, its
 * heading trail and its text (plus a counter for repeats within one
 * call). Unchanged chunks keep their id when other parts of an article
 * change, so a re-index only needs to embed ids it has not stored and
 * delete stored ids that are gone.
 */
final class Chunker
{
    /** UUID namespace for chunk ids (random, fixed forever: changing it changes every id). */
    public const ID_NAMESPACE = '5752589b-5837-41af-877f-e84fe99b395e';

    private const HEADINGS = ['H1' => 1, 'H2' => 2, 'H3' => 3, 'H4' => 4, 'H5' => 5, 'H6' => 6];

    /** Rendered as one block (unless they contain block-level structure, like layout tables). */
    private const ATOMIC = ['P', 'PRE', 'TABLE', 'UL', 'OL', 'DL', 'BLOCKQUOTE', 'FIGCAPTION', 'ADDRESS'];

    /** Structure that makes an element a container to descend into rather than inline text. */
    private const BLOCK_SELECTOR = 'h1, h2, h3, h4, h5, h6, p, pre, table, ul, ol, dl, blockquote, figcaption,'
        . ' address, div, section, article, main, details, summary, figure, header, footer, aside, nav';

    /** Always descended into, even when holding only text (it is still its own block). */
    private const CONTAINERS = ['DIV', 'SECTION', 'ARTICLE', 'MAIN', 'TABLE', 'TBODY', 'THEAD', 'TR', 'TD', 'TH', 'LI', 'DD', 'DT'];

    /** Tables holding these are page layout, not data. */
    private const LAYOUT_SELECTOR = 'h1, h2, h3, h4, h5, h6, p, pre, table, div';

    /**
     * @param string $scope identifies the document, e.g. archive and path;
     *                      part of every chunk id
     * @return list<Chunk>
     */
    public static function chunk(string $html, int $maxChars = 2000, int $overlapChars = 0, string $scope = '', bool $images = true): array
    {
        if ($maxChars < 1) {
            throw new \InvalidArgumentException('maxChars must be >= 1');
        }
        if ($overlapChars < 0 || $overlapChars >= $maxChars) {
            throw new \InvalidArgumentException('overlapChars must be >= 0 and < maxChars');
        }
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8');
        if ($images) {
            HtmlCleaner::imagesToText($doc->body ?? $doc);
        }

        /** @var list<array{list<string>, string}> $blocks [headings, text] */
        $blocks = [];
        $stack = [];
        $inline = '';
        self::walk($doc->body ?? $doc, $blocks, $stack, $inline);
        self::flushInline($blocks, $stack, $inline);

        $chunks = [];
        $section = [];
        $headings = [];
        foreach ($blocks as [$blockHeadings, $text]) {
            if ($blockHeadings !== $headings && $section !== []) {
                self::emit($chunks, $section, $headings, $maxChars, $overlapChars);
                $section = [];
            }
            $headings = $blockHeadings;
            $section[] = $text;
        }
        if ($section !== []) {
            self::emit($chunks, $section, $headings, $maxChars, $overlapChars);
        }

        $seen = [];
        foreach ($chunks as $i => [$chunkHeadings, $text]) {
            $key = implode("\x1f", $chunkHeadings) . "\0" . $text;
            $repeat = $seen[$key] = ($seen[$key] ?? -1) + 1;
            $chunks[$i] = new Chunk($i, $text, $chunkHeadings, self::uuid5("$scope\0$key\0$repeat"));
        }
        return $chunks;
    }

    // ------------------------------------------------------------- structure

    /**
     * @param list<array{list<string>, string}> $blocks
     * @param array<int, array{int, string}> $stack open headings as [level, text]
     */
    private static function walk(Node $node, array &$blocks, array &$stack, string &$inline): void
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof Element) {
                if ($child->nodeType === XML_TEXT_NODE) {
                    $inline .= $child->textContent;
                }
                continue;
            }
            $tag = $child->tagName;
            if (isset(self::HEADINGS[$tag])) {
                self::flushInline($blocks, $stack, $inline);
                $text = preg_replace('/\s+/u', ' ', trim((string) $child->textContent)) ?? '';
                if ($text !== '') {
                    $level = self::HEADINGS[$tag];
                    while ($stack !== [] && $stack[array_key_last($stack)][0] >= $level) {
                        array_pop($stack);
                    }
                    $stack[] = [$level, $text];
                }
            } elseif (in_array($tag, self::ATOMIC, true)
                && !($tag === 'TABLE' && $child->querySelector(self::LAYOUT_SELECTOR) !== null)) {
                self::flushInline($blocks, $stack, $inline);
                self::addBlock($blocks, $stack, HtmlCleaner::nodeText($child));
            } elseif (in_array($tag, self::CONTAINERS, true) || $child->querySelector(self::BLOCK_SELECTOR) !== null) {
                // a container: blocks inside it start fresh
                self::flushInline($blocks, $stack, $inline);
                self::walk($child, $blocks, $stack, $inline);
                self::flushInline($blocks, $stack, $inline);
            } elseif ($tag === 'BR') {
                $inline .= ' ';
            } elseif (!in_array($tag, ['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE'], true)) {
                // inline markup (links, emphasis): its text, spacing as written
                $inline .= $child->textContent;
            }
        }
    }

    /**
     * @param list<array{list<string>, string}> $blocks
     * @param array<int, array{int, string}> $stack
     */
    private static function flushInline(array &$blocks, array $stack, string &$inline): void
    {
        $text = trim(preg_replace('/\s+/u', ' ', $inline) ?? '');
        $inline = '';
        self::addBlock($blocks, $stack, $text);
    }

    /**
     * @param list<array{list<string>, string}> $blocks
     * @param array<int, array{int, string}> $stack
     */
    private static function addBlock(array &$blocks, array $stack, string $text): void
    {
        if (trim($text) !== '') {
            $blocks[] = [array_column($stack, 1), $text];
        }
    }

    // -------------------------------------------------------------- packing

    /**
     * @param list<array{list<string>, string}> $chunks [headings, text]
     * @param list<string> $section block texts
     * @param list<string> $headings
     * @param positive-int $max
     */
    private static function emit(array &$chunks, array $section, array $headings, int $max, int $overlap): void
    {
        $units = [];
        foreach ($section as $text) {
            foreach (self::split($text, $max, 0) as $i => [$piece, $joiner]) {
                $units[] = [$piece, $i === 0 ? "\n\n" : $joiner];
            }
        }
        foreach (self::pack($units, $max, $overlap) as [$text]) {
            $chunks[] = [$headings, $text];
        }
    }

    /**
     * $text cut into pieces of at most $max characters, each with the
     * separator that preceded it in $text ('' for the first).
     *
     * @param positive-int $max
     * @return list<array{string, string}>
     */
    private static function split(string $text, int $max, int $level): array
    {
        if (self::len($text) <= $max) {
            return [[$text, '']];
        }
        [$parts, $separator] = match ($level) {
            0 => [explode("\n\n", $text), "\n\n"],
            1 => [explode("\n", $text), "\n"],
            2 => [preg_split('/(?<=[.!?。！？])\s+/u', $text) ?: [$text], ' '],
            3 => [preg_split('/\s+/u', $text) ?: [$text], ' '],
            default => [mb_str_split($text, $max), ''],
        };
        if (count($parts) === 1) {
            return self::split($text, $max, $level + 1);
        }
        $units = [];
        foreach ($parts as $i => $part) {
            foreach (self::split($part, $max, $level + 1) as $j => [$piece, $joiner]) {
                $units[] = [$piece, $j > 0 ? $joiner : ($i > 0 ? $separator : '')];
            }
        }
        return self::pack($units, $max, 0);
    }

    /**
     * Greedily joins units (each at most $max characters) into pieces of
     * at most $max, keeping each unit's preceding separator. With
     * $overlap, a new piece starts with the previous piece's tail.
     *
     * @param list<array{string, string}> $units [text, separator before it]
     * @return list<array{string, string}> [text, separator before the first unit]
     */
    private static function pack(array $units, int $max, int $overlap): array
    {
        $pieces = [];
        $current = null;
        $lead = '';
        foreach ($units as [$text, $joiner]) {
            if ($current === null) {
                [$current, $lead] = [$text, $joiner];
                continue;
            }
            if (self::len($current) + self::len($joiner) + self::len($text) <= $max) {
                $current .= $joiner . $text;
                continue;
            }
            $pieces[] = [$current, $lead];
            $tail = self::tail($current, min($overlap, $max - self::len($text) - self::len($joiner)));
            $current = $tail === '' ? $text : $tail . $joiner . $text;
            $lead = $joiner;
        }
        if ($current !== null) {
            $pieces[] = [$current, $lead];
        }
        return $pieces;
    }

    /**
     * The last $chars characters of $text or fewer, starting at a sentence
     * or line boundary when the window holds one, else at a word boundary.
     */
    private static function tail(string $text, int $chars): string
    {
        if ($chars <= 0) {
            return '';
        }
        if (self::len($text) <= $chars) {
            return $text;
        }
        $tail = mb_substr($text, -$chars);
        if (preg_match('/(?:[.!?。！？]\s+|\n)(?=\S)/u', $tail, $m, PREG_OFFSET_CAPTURE) === 1) {
            return trim(substr($tail, $m[0][1] + strlen($m[0][0])));
        }
        // drop the partial first word
        return trim(preg_replace('/^\S*\s+/u', '', $tail, 1) ?? '');
    }

    /** RFC 4122 version-5 (SHA-1, name-based) UUID of $name in ID_NAMESPACE. */
    public static function uuid5(string $name): string
    {
        $hash = sha1((string) hex2bin(str_replace('-', '', self::ID_NAMESPACE)) . $name);
        return sprintf(
            '%s-%s-%04x-%04x-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            (hexdec(substr($hash, 12, 4)) & 0x0fff) | 0x5000,
            (hexdec(substr($hash, 16, 4)) & 0x3fff) | 0x8000,
            substr($hash, 20, 12),
        );
    }

    private static function len(string $text): int
    {
        return mb_strlen($text);
    }
}
