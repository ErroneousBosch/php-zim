<?php

declare(strict_types=1);

namespace OpenZim;

/** One directory entry of a ZIM archive. */
final class Dirent
{
    public function __construct(
        public readonly int $index,
        public readonly string $namespace,
        public readonly string $path,
        public readonly string $title,
        public readonly string $mimeType,
        public readonly int $mimetypeId,
        public readonly bool $isRedirect,
        public readonly ?int $redirectIndex,
        public readonly ?int $clusterNum,
        public readonly ?int $blobNum,
        public readonly int $revision,
        public readonly string $parameters,
    ) {
    }

    /** Redirects, link targets and deleted entries carry no content. */
    public function isSpecial(): bool
    {
        return $this->mimetypeId === ZimArchive::MIME_REDIRECT
            || $this->mimetypeId === ZimArchive::MIME_LINKTARGET
            || $this->mimetypeId === ZimArchive::MIME_DELETED;
    }
}
