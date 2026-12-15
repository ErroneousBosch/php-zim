<?php

declare(strict_types=1);

namespace OpenZim;

/**
 * A text document from an archive, whatever the scraper stored it as: an
 * HTML article, a Markdown lesson, a video's description and transcript,
 * a book (see ZimArchive::documents()).
 */
final readonly class Document
{
    /**
     * @param int $index the source entry (resume point for documents())
     * @param string $path the source entry's path; identifies the document
     * @param string $html the content as an HTML fragment, ready for Chunker
     * @param string|null $url the original web address, when known
     * @param string|null $language the language of the text the reader
     *        chose (e.g. a transcript's), when it may differ from the
     *        archive's Language metadata
     */
    public function __construct(
        public int $index,
        public string $path,
        public string $title,
        public string $html,
        public ?string $url = null,
        public ?string $language = null,
    ) {
    }
}
