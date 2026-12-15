<?php

declare(strict_types=1);

namespace OpenZim;

/** One piece of an article, sized for embedding. */
final readonly class Chunk
{
    /**
     * @param int $ordinal position within the article, from 0
     * @param string $text plain text (see HtmlCleaner::toText())
     * @param list<string> $headings the headings this chunk sits under, outermost first
     * @param string $id content-derived UUID (see Chunker::chunk()); '' when built by hand
     */
    public function __construct(
        public int $ordinal,
        public string $text,
        public array $headings,
        public string $id = '',
    ) {
    }

    /** The heading trail, e.g. "History › Early period"; '' at the top of the article. */
    public function headingPath(string $separator = ' › '): string
    {
        return implode($separator, $this->headings);
    }

    /**
     * The text preceded by "Title › Heading › Subheading" and a blank line,
     * so the chunk carries its context when embedded on its own. The title
     * is not repeated when the article's first heading already is the
     * title; with neither, the text is returned as is.
     */
    public function withContext(string $title = '', string $separator = ' › '): string
    {
        $trail = $this->headings;
        if ($title !== '' && ($trail[0] ?? null) !== $title) {
            array_unshift($trail, $title);
        }
        return $trail === [] ? $this->text : implode($separator, $trail) . "\n\n" . $this->text;
    }
}
