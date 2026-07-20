<?php

declare(strict_types=1);

namespace PageFlow\Media;

final class StoredImage
{
    public function __construct(
        public readonly string $publicId,
        public readonly string $purpose,
        public readonly string $originalStorageKey,
        public readonly string $servedStorageKey,
        public readonly string $originalSha256,
        public readonly string $servedSha256,
        public readonly string $originalMime,
        public readonly int $originalBytes,
        public readonly int $servedBytes,
        public readonly int $width,
        public readonly int $height
    ) {
    }

    /** @return array<string, string> */
    public function servedHeaders(): array
    {
        return [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="' . $this->publicId . '.png"',
            'Cache-Control' => 'private, max-age=3600',
        ];
    }
}
