<?php

declare(strict_types=1);

namespace OpenZim\Reader;

/**
 * A small Markdown-to-HTML converter for chunking: ATX headings, fenced
 * code, lists, block quotes and paragraphs. Inline HTML passes through
 * (lesson Markdown uses it); inline code, emphasis markers and links are
 * reduced to their text. Not a full CommonMark implementation.
 */
final class Markdown
{
    private string $html = '';
    /** @var list<string> lines of the open paragraph */
    private array $paragraph = [];
    /** 'ul', 'ol' or null: the open list */
    private ?string $list = null;

    private function __construct()
    {
    }

    public static function toHtml(string $markdown): string
    {
        $converter = new self();
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
        for ($i = 0; $i < count($lines); $i++) {
            $i = $converter->line($lines, $i);
        }
        $converter->closeBlocks();
        return $converter->html;
    }

    /**
     * Handles $lines[$i]; returns the index of the last line consumed.
     *
     * @param list<string> $lines
     */
    private function line(array $lines, int $i): int
    {
        $line = $lines[$i];
        if (preg_match('/^\s*(```|~~~)/', $line, $fence) === 1) {
            $this->closeBlocks();
            $code = [];
            for ($i++; $i < count($lines) && preg_match('/^\s*' . preg_quote($fence[1], '/') . '/', $lines[$i]) !== 1; $i++) {
                $code[] = $lines[$i];
            }
            $this->html .= '<pre>' . self::escape(implode("\n", $code)) . "</pre>\n";
            return $i;
        }
        if (trim($line) === '') {
            $this->closeBlocks();
            return $i;
        }
        if (preg_match('/^(#{1,6})\s+(.*?)\s*#*$/', $line, $m) === 1) {
            $this->closeBlocks();
            $level = min(6, strlen($m[1]) + 1); // below the section's h2
            $this->html .= "<h$level>" . self::inline($m[2]) . "</h$level>\n";
            return $i;
        }
        if (preg_match('/^\s*([-*+]|\d+[.)])\s+(.*)$/', $line, $m) === 1) {
            $type = ctype_digit($m[1][0]) ? 'ol' : 'ul';
            if ($this->paragraph !== [] || ($this->list !== null && $this->list !== $type)) {
                $this->closeBlocks();
            }
            if ($this->list === null) {
                $this->html .= "<$type>\n";
                $this->list = $type;
            }
            $this->html .= '<li>' . self::inline($m[2]) . "</li>\n";
            return $i;
        }
        if (preg_match('/^\s*>\s?(.*)$/', $line, $m) === 1) {
            $this->closeBlocks();
            $this->html .= '<blockquote><p>' . self::inline($m[1]) . "</p></blockquote>\n";
            return $i;
        }
        if ($this->list !== null) {
            $this->closeBlocks();
        }
        $this->paragraph[] = trim($line);
        return $i;
    }

    private function closeBlocks(): void
    {
        if ($this->paragraph !== []) {
            $this->html .= '<p>' . self::inline(implode(' ', $this->paragraph)) . "</p>\n";
            $this->paragraph = [];
        }
        if ($this->list !== null) {
            $this->html .= "</{$this->list}>\n";
            $this->list = null;
        }
    }

    private static function inline(string $text): string
    {
        // `code` keeps its content, escaped, and is set aside so emphasis
        // markers inside it survive; links and images become their text;
        // paired emphasis markers are dropped
        $code = [];
        $text = preg_replace_callback('/`([^`]+)`/', function (array $m) use (&$code): string {
            $code[] = '<code>' . self::escape($m[1]) . '</code>';
            return "\x00" . (count($code) - 1) . "\x00";
        }, $text) ?? $text;
        $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $text) ?? $text;
        $text = preg_replace('/(\*\*|__)(?!\s)(.+?)(?<!\s)\1/', '$2', $text) ?? $text;
        $text = preg_replace('/(?<![\w*])([*_])(?![\s*])(.+?)(?<![\s*])\1(?![\w*])/', '$2', $text) ?? $text;
        return preg_replace_callback('/\x00(\d+)\x00/', fn (array $m): string => $code[(int) $m[1]], $text) ?? $text;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
