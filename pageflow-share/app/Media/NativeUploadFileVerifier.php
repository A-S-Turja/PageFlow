<?php

declare(strict_types=1);

namespace PageFlow\Media;

final class NativeUploadFileVerifier implements UploadFileVerifier
{
    public function isUploadedFile(string $path): bool
    {
        return is_uploaded_file($path);
    }
}
