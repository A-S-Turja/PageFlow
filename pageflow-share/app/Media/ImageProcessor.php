<?php

declare(strict_types=1);

namespace PageFlow\Media;

interface ImageProcessor
{
    /**
     * @return array{available: bool, backend: string, input_mimes: list<string>, output_mime: string, reason: string}
     */
    public function capability(): array;

    /** @return array{width: int, height: int, bytes: int, mime: string} */
    public function reencode(
        string $sourcePath,
        string $sourceMime,
        string $destinationPath,
        int $maximumWidth,
        int $maximumHeight
    ): array;
}
