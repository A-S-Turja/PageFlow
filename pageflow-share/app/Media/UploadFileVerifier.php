<?php

declare(strict_types=1);

namespace PageFlow\Media;

interface UploadFileVerifier
{
    public function isUploadedFile(string $path): bool;
}
