<?php

declare(strict_types=1);

namespace OpenZim;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;

/**
 * Reduces a ZIM article's HTML to its main content, for text extraction
 * and embedding. The profile is chosen from the archive's Scraper metadata:
 *
 * - mwoffliner (MediaWiki): the parser output, without reference lists,
 *   citation markers, edit links, navboxes, tables of contents or the ZIM
 *   footer. Infoboxes are kept (they carry facts).
 * - sotoki (StackExchange): the question, then each answer under an
 *   "Answer (score N, accepted)" heading (h1; headings inside posts are
 *   demoted one level); votes, user cards and comments
 *   are dropped.
 * - papers2zim (Project Gutenberg books): the generic profile without
 *   Gutenberg's licence header and footer (#pg-header, #pg-footer).
 * - anything else: the first main/article/[role=main] element, or the
 *   body, without navigation and page furniture.
 *
 * The page title is not added; it is the entry's Dirent::$title.
 *
 * Text extraction (toText(), and Chunker) reads an image as
 * "[Image: <alt text>]" when its alt text describes it; see imageText().
 */
final class HtmlCleaner
{
    /** Removed from every profile's output. */
    private const ALWAYS_REMOVE = 'script, style, noscript, template, link, meta, svg, iframe, object, embed,'
        . ' form, button, input, select, textarea, [hidden], [aria-hidden="true"]';

    private const MEDIAWIKI_ROOTS = ['.mw-parser-output', '#mw-content-text', '#bodyContent', '#content'];

    private const MEDIAWIKI_REMOVE = '.mw-references-wrap, ol.references, sup.reference, .mw-cite-backlink,'
        . ' .mw-editsection, .navbox, .vertical-navbox, .navbox-styles, #toc, .toc, .mw-jump-link,'
        . ' .catlinks, .zim-footer, .noprint, .mw-empty-elt';

    /** Project Gutenberg's standard licence/boilerplate sections. */
    private const GUTENBERG_REMOVE = '#pg-header, #pg-footer, .pg-boilerplate, #pg-machine-header,'
        . ' #pg-start-separator, #pg-end-separator';

    private const GENERIC_ROOTS = ['main', 'article', '[role="main"]'];

    /**
     * Alt texts that say nothing about the image (uploaders' and editors'
     * defaults), as lowercase letters and digits only: "[enter image
     * description here]" and "enter image descriptionhere" match too.
     */
    private const PLACEHOLDER_ALTS = [
        'enterimagedescriptionhere', 'alttext', 'alt', 'image', 'img', 'imgur', 'picture', 'photo',
        'screenshot', 'icon', 'logo', 'thumbnail', 'thumb', 'untitled', 'graphic', 'figure', 'null', 'none',
    ];

    /** Images no larger than this (width and height, in pixels) are icons. */
    private const ICON_PIXELS = 48;

    private const GENERIC_REMOVE = 'nav, aside, body > header, body > footer, [role="navigation"],'
        . ' [role="banner"], [role="contentinfo"], .noprint';

    /**
     * The main-content HTML of $html (a fragment, not a full document).
     *
     * @param string $scraper the archive's Scraper metadata, e.g. 'mwoffliner 1.17.2'
     */
    public static function clean(string $html, string $scraper = ''): string
    {
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $scraper = strtolower($scraper);
        $root = match (true) {
            str_starts_with($scraper, 'mwoffliner') => self::mediawiki($doc),
            str_starts_with($scraper, 'sotoki') => self::stackExchange($doc) ?? self::generic($doc),
            str_starts_with($scraper, 'papers2zim') => self::gutenberg($doc),
            default => self::generic($doc),
        };
        if ($root === null) {
            return '';
        }
        self::removeAll($root, self::ALWAYS_REMOVE);
        return $root->innerHTML;
    }

    /**
     * Plain text of an HTML fragment: block elements become paragraphs,
     * list items and table rows lines, table cells tab-separated, and runs
     * of whitespace collapse except inside <pre>.
     */
    public static function toText(string $html, bool $images = true): string
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8');
        $root = $doc->body ?? $doc;
        if ($images) {
            self::imagesToText($root);
        }
        return self::nodeText($root);
    }

    /**
     * The text an image contributes, from its alt text: null when the alt
     * is empty or says nothing beyond what is already there, i.e. a
     * placeholder ("enter image description here", "image"), fewer than
     * three letters ("1A"), a file name,
     * the text of its own caption, or the image is an icon (width and
     * height both at most 48 px) or marked presentational.
     */
    public static function imageText(Element $img): ?string
    {
        $alt = trim(preg_replace('/\s+/u', ' ', (string) $img->getAttribute('alt')) ?? '');
        $letters = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($alt)) ?? '';
        if (preg_match_all('/\p{L}/u', $alt) < 3 || in_array($letters, self::PLACEHOLDER_ALTS, true)
            || str_contains($letters, 'enterimagedescription')
            || preg_match('/^[^\s]*\.(?:png|jpe?g|gif|svg|webp|bmp|tiff?|avif)$/i', $alt) === 1
            || in_array($img->getAttribute('role'), ['presentation', 'none'], true)) {
            return null;
        }
        $width = $img->getAttribute('width');
        $height = $img->getAttribute('height');
        if (is_numeric($width) && is_numeric($height) && (int) $width <= self::ICON_PIXELS && (int) $height <= self::ICON_PIXELS) {
            return null;
        }
        $caption = self::captionOf($img);
        if ($caption !== null && str_contains(mb_strtolower($caption), mb_strtolower($alt))) {
            return null;
        }
        return $alt;
    }

    /** The caption of the figure an image sits in (figcaption, or MediaWiki's .thumbcaption), or null. */
    public static function captionOf(Element $img): ?string
    {
        $caption = $img->closest('figure, .thumb')?->querySelector('figcaption, .thumbcaption');
        if ($caption === null) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', (string) $caption->textContent) ?? '');
        return $text === '' ? null : $text;
    }

    /**
     * Replaces each image under $root with "[Image: <alt>]" text where
     * imageText() finds its alt text informative (others stay, adding no
     * text).
     *
     * @internal used by toText() and Chunker
     */
    public static function imagesToText(Node $root): void
    {
        if (!$root instanceof Element && !$root instanceof \Dom\Document) {
            return;
        }
        foreach (iterator_to_array($root->querySelectorAll('img')) as $img) {
            $text = self::imageText($img);
            if ($text !== null) {
                $img->replaceWith(" [Image: $text] ");
            }
        }
    }

    /**
     * Plain text of one DOM node, laid out like toText().
     *
     * @internal used by Chunker
     */
    public static function nodeText(Node $node): string
    {
        $pre = $node instanceof Element && $node->tagName === 'PRE';
        $out = '';
        self::appendText($node, $out, $pre);
        // a <pre> keeps its first line's indentation
        return $pre ? trim($out, "\n") : trim($out);
    }

    // -------------------------------------------------------------- profiles

    private static function mediawiki(HTMLDocument $doc): ?Element
    {
        $root = self::firstMatch($doc, self::MEDIAWIKI_ROOTS) ?? $doc->body;
        if ($root !== null) {
            self::removeAll($root, self::MEDIAWIKI_REMOVE);
        }
        return $root;
    }

    /** The question and its answers rebuilt as a flat fragment; null when the page is not a question. */
    private static function stackExchange(HTMLDocument $doc): ?Element
    {
        $question = $doc->querySelector('#question .js-post-body');
        if ($question === null) {
            return null;
        }
        $out = $doc->createElement('div');
        $out->append(self::heading($doc, 'Question'), self::demoteHeadings($doc, $question));
        foreach ($doc->querySelectorAll('#answers .answer') as $answer) {
            $body = $answer->querySelector('.js-post-body');
            if ($body === null) {
                continue;
            }
            $label = 'Answer';
            $score = $answer->getAttribute('data-score');
            $notes = $score !== null && $score !== '' ? ["score $score"] : [];
            if ($answer->classList->contains('accepted-answer')) {
                $notes[] = 'accepted';
            }
            if ($notes !== []) {
                $label .= ' (' . implode(', ', $notes) . ')';
            }
            $out->append(self::heading($doc, $label), self::demoteHeadings($doc, $body));
        }
        return $out;
    }

    /** A Project Gutenberg book: the generic profile without the licence header and footer. */
    private static function gutenberg(HTMLDocument $doc): ?Element
    {
        foreach ($doc->querySelectorAll(self::GUTENBERG_REMOVE) as $node) {
            $node->remove();
        }
        return self::generic($doc);
    }

    private static function generic(HTMLDocument $doc): ?Element
    {
        $root = self::firstMatch($doc, self::GENERIC_ROOTS) ?? $doc->body;
        if ($root !== null) {
            // body-level header/footer selectors only match from the document
            foreach ($doc->querySelectorAll(self::GENERIC_REMOVE) as $node) {
                if ($node !== $root && !$node->contains($root)) {
                    $node->remove();
                }
            }
        }
        return $root;
    }

    // --------------------------------------------------------------- helpers

    /** @param string[] $selectors */
    private static function firstMatch(HTMLDocument $doc, array $selectors): ?Element
    {
        foreach ($selectors as $selector) {
            $match = $doc->querySelector($selector);
            if ($match !== null) {
                return $match;
            }
        }
        return null;
    }

    private static function removeAll(Element $root, string $selector): void
    {
        foreach ($root->querySelectorAll($selector) as $node) {
            $node->remove();
        }
    }

    /** A top-level (h1) heading; post headings are demoted below it. */
    private static function heading(HTMLDocument $doc, string $text): Element
    {
        $h = $doc->createElement('h1');
        $h->textContent = $text;
        return $h;
    }

    /** $root with every heading one level lower (h1 becomes h2, ...; h6 stays). */
    private static function demoteHeadings(HTMLDocument $doc, Element $root): Element
    {
        foreach ($root->querySelectorAll('h1, h2, h3, h4, h5') as $heading) {
            $level = (int) substr($heading->tagName, 1);
            $demoted = $doc->createElement('h' . ($level + 1));
            $demoted->append(...$heading->childNodes);
            $heading->replaceWith($demoted);
        }
        return $root;
    }

    /** Elements whose content is never text. */
    private const NO_TEXT = ['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE', 'HEAD', 'TITLE'];

    private const BLOCKS = [
        'ADDRESS', 'ARTICLE', 'ASIDE', 'BLOCKQUOTE', 'DD', 'DETAILS', 'DIV', 'DL', 'DT', 'FIELDSET',
        'FIGCAPTION', 'FIGURE', 'FOOTER', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HEADER', 'HR', 'MAIN',
        'NAV', 'OL', 'P', 'PRE', 'SECTION', 'SUMMARY', 'TABLE', 'UL',
    ];

    private static function appendText(Node $node, string &$out, bool $pre): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof Element) {
                $tag = $child->tagName;
                if (in_array($tag, self::NO_TEXT, true)) {
                    continue;
                }
                if ($tag === 'BR') {
                    self::breakLine($out, 1);
                    continue;
                }
                $breaks = in_array($tag, self::BLOCKS, true) ? 2 : ($tag === 'LI' || $tag === 'TR' ? 1 : 0);
                self::breakLine($out, $breaks);
                self::appendText($child, $out, $pre || $tag === 'PRE');
                self::breakLine($out, $breaks);
                if ($tag === 'TD' || $tag === 'TH') {
                    $out .= "\t";
                }
            } elseif ($child->nodeType === XML_TEXT_NODE) {
                $text = (string) $child->textContent;
                if (!$pre) {
                    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
                    if ($out === '' || str_ends_with($out, "\n") || str_ends_with($out, ' ')) {
                        $text = ltrim($text, ' ');
                    }
                }
                $out .= $text;
            }
        }
    }

    /** Ends $out with at least $count newlines (none at the start), dropping trailing spaces and tabs. */
    private static function breakLine(string &$out, int $count): void
    {
        if ($count === 0 || $out === '') {
            return;
        }
        $out = rtrim($out, " \t");
        $have = strlen($out) - strlen(rtrim($out, "\n"));
        if ($have < $count) {
            $out .= str_repeat("\n", $count - $have);
        }
    }
}
