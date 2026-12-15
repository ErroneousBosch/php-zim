<?php

declare(strict_types=1);

namespace OpenZim;

/**
 * Turns one scraper's storage format into Documents (see
 * ZimArchive::documents(), which applies ordering, resume, sharding and
 * path filters to the entries a reader names).
 */
interface DocumentReader
{
    /**
     * The entries documents are built from, in index (path) order.
     *
     * @return iterable<int, Dirent>
     */
    public function entries(ZimArchive $zim): iterable;

    /** The document for one of entries(), or null when it holds none. */
    public function document(ZimArchive $zim, Dirent $entry): ?Document;
}
