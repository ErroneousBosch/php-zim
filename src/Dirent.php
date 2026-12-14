<?php

declare(strict_types=1);

namespace OpenZim;

/** One directory entry of a ZIM archive. */
final readonly class Dirent
{
    public function __construct(
        public int $index,
        public string $namespace,
        public string $path,
        public string $title,
        public string $mimeType,
        public int $mimetypeId,
        public bool $isRedirect,
        public ?int $redirectIndex,
        public ?int $clusterNum,
        public ?int $blobNum,
        public int $revision,
        public string $parameters,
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
