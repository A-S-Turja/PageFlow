<?php

declare(strict_types=1);

namespace PageFlow\Media;

use finfo;
use RuntimeException;
use Throwable;

final class ImageUploadService
{
    public const MAX_ORIGINAL_BYTES = 10485760;
    public const MAX_SERVED_BYTES = 15728640;
    public const MAX_SOURCE_DIMENSION = 12000;
    public const MAX_SOURCE_PIXELS = 40000000;
    public const MAX_SERVED_DIMENSION = 4096;

    /** @var array<string, list<string>> */
    private const EXTENSIONS = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
    ];

    private const PURPOSES = ['profile', 'author', 'book_cover', 'news'];

    private readonly string $privateRoot;

    public function __construct(
        string $privateRoot,
        private readonly ImageProcessor $processor,
        ?UploadFileVerifier $uploadVerifier = null
    ) {
        $this->privateRoot = $this->validatePrivateRoot($privateRoot);
        $this->uploadVerifier = $uploadVerifier ?? new NativeUploadFileVerifier();
    }

    private readonly UploadFileVerifier $uploadVerifier;

    /**
     * @param array<string, mixed> $upload One normalized PHP $_FILES entry.
     */
    public function store(array $upload, string $purpose): StoredImage
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new MediaRejected('The image purpose is invalid.');
        }
        $candidate = $this->validateUpload($upload);
        $capability = $this->processor->capability();
        if (!$capability['available']
            || !in_array($candidate['mime'], $capability['input_mimes'], true)
            || $capability['output_mime'] !== 'image/png'
        ) {
            throw new MediaUnavailable('Safe image decoding and re-encoding are unavailable.');
        }

        $originalDirectory = $this->privateDirectory('originals');
        $servedDirectory = $this->privateDirectory('served');
        $allocation = $this->allocateOriginal($originalDirectory, $servedDirectory);
        $publicId = $allocation['public_id'];
        $originalPath = $allocation['original_path'];
        $servedPath = $allocation['served_path'];
        $originalHandle = $allocation['handle'];
        $stored = false;

        try {
            $source = fopen($candidate['path'], 'rb');
            if (!is_resource($source)) {
                throw new MediaRejected('The uploaded image could not be read.');
            }
            $copied = stream_copy_to_stream($source, $originalHandle, self::MAX_ORIGINAL_BYTES + 1);
            fclose($source);
            fflush($originalHandle);
            fclose($originalHandle);
            chmod($originalPath, 0600);
            if (!is_int($copied) || $copied !== $candidate['bytes']) {
                throw new MediaRejected('The uploaded image changed while it was being secured.');
            }
            $originalHash = hash_file('sha256', $originalPath);
            if (!is_string($originalHash) || !hash_equals($candidate['sha256'], $originalHash)) {
                throw new MediaRejected('The uploaded image changed while it was being secured.');
            }

            $derivative = $this->processor->reencode(
                $originalPath,
                $candidate['mime'],
                $servedPath,
                self::MAX_SERVED_DIMENSION,
                self::MAX_SERVED_DIMENSION
            );
            $this->validateDerivative($servedPath, $derivative);
            $servedHash = hash_file('sha256', $servedPath);
            if (!is_string($servedHash)) {
                throw new MediaRejected('The secured image could not be fingerprinted.');
            }
            $stored = true;
            return new StoredImage(
                $publicId,
                $purpose,
                'originals/' . $publicId . '.bin',
                'served/' . $publicId . '.png',
                $originalHash,
                $servedHash,
                $candidate['mime'],
                $candidate['bytes'],
                $derivative['bytes'],
                $derivative['width'],
                $derivative['height']
            );
        } catch (Throwable $exception) {
            if (is_resource($originalHandle)) {
                fclose($originalHandle);
            }
            if (!$stored) {
                $this->removeNewFile($servedPath);
                $this->removeNewFile($originalPath);
            }
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $upload
     * @return array{path: string, bytes: int, mime: string, width: int, height: int, sha256: string}
     */
    private function validateUpload(array $upload): array
    {
        foreach (['error', 'tmp_name', 'name', 'size'] as $required) {
            if (!array_key_exists($required, $upload)) {
                throw new MediaRejected('The upload metadata is incomplete.');
            }
        }
        if (!is_int($upload['error']) || $upload['error'] !== UPLOAD_ERR_OK) {
            throw new MediaRejected('The image upload did not complete successfully.');
        }
        if (!is_string($upload['tmp_name']) || !str_starts_with($upload['tmp_name'], '/')
            || !is_file($upload['tmp_name']) || is_link($upload['tmp_name'])
        ) {
            throw new MediaRejected('The uploaded image file is invalid.');
        }
        $path = realpath($upload['tmp_name']);
        if ($path === false || $path !== $upload['tmp_name']
            || !$this->uploadVerifier->isUploadedFile($path)
        ) {
            throw new MediaRejected('The uploaded image file is untrusted.');
        }
        if (!is_string($upload['name'])) {
            throw new MediaRejected('The uploaded image name is invalid.');
        }
        $extension = $this->validateClientName($upload['name']);
        $bytes = filesize($path);
        if (!is_int($bytes) || $bytes < 1 || $bytes > self::MAX_ORIGINAL_BYTES
            || !is_int($upload['size']) || $upload['size'] !== $bytes
        ) {
            throw new MediaRejected('The uploaded image size is invalid.');
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($mime) || !array_key_exists($mime, self::EXTENSIONS)
            || !in_array($extension, self::EXTENSIONS[$mime], true)
        ) {
            throw new MediaRejected('The uploaded image type does not match its file name.');
        }
        $dimensions = @getimagesize($path);
        if (!is_array($dimensions) || !isset($dimensions[0], $dimensions[1], $dimensions['mime'])
            || (string) $dimensions['mime'] !== $mime
        ) {
            throw new MediaRejected('The uploaded image header is invalid.');
        }
        $width = (int) $dimensions[0];
        $height = (int) $dimensions[1];
        if ($width < 1 || $height < 1
            || $width > self::MAX_SOURCE_DIMENSION || $height > self::MAX_SOURCE_DIMENSION
            || $width > intdiv(self::MAX_SOURCE_PIXELS, $height)
        ) {
            throw new MediaRejected('The uploaded image dimensions are unsafe.');
        }
        $contents = file_get_contents($path);
        if (!is_string($contents) || strlen($contents) !== $bytes
            || !$this->hasExactContainer($contents, $mime)
            || $this->containsActivePayload($contents)
        ) {
            throw new MediaRejected('The uploaded image container is unsafe.');
        }
        $sha256 = hash('sha256', $contents);
        return compact('path', 'bytes', 'mime', 'width', 'height', 'sha256');
    }

    private function validateClientName(string $name): string
    {
        if ($name === '' || strlen($name) > 200 || basename($name) !== $name
            || str_contains($name, "\0") || str_contains($name, '/') || str_contains($name, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
            || substr_count($name, '.') !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]{0,180}\.([A-Za-z0-9]{2,5})$/D', $name, $matches) !== 1
        ) {
            throw new MediaRejected('The uploaded image name is unsafe.');
        }
        return strtolower($matches[1]);
    }

    private function hasExactContainer(string $contents, string $mime): bool
    {
        if ($mime === 'image/png') {
            return str_starts_with($contents, "\x89PNG\r\n\x1A\n")
                && str_ends_with($contents, "\x00\x00\x00\x00IEND\xAE\x42\x60\x82");
        }
        if ($mime === 'image/jpeg') {
            return str_starts_with($contents, "\xFF\xD8")
                && str_ends_with($contents, "\xFF\xD9");
        }
        if ($mime === 'image/webp' && strlen($contents) >= 12
            && substr($contents, 0, 4) === 'RIFF' && substr($contents, 8, 4) === 'WEBP'
        ) {
            $size = unpack('Vsize', substr($contents, 4, 4));
            return is_array($size) && (int) $size['size'] + 8 === strlen($contents);
        }
        return false;
    }

    private function containsActivePayload(string $contents): bool
    {
        foreach (['<?php', '<?=', '<script', 'javascript:', '%PDF-'] as $signature) {
            if (stripos($contents, $signature) !== false) {
                return true;
            }
        }
        return false;
    }

    /** @param array{width: int, height: int, bytes: int, mime: string} $derivative */
    private function validateDerivative(string $path, array $derivative): void
    {
        $permissions = fileperms($path);
        $contents = is_file($path) && !is_link($path) ? file_get_contents($path) : false;
        if ($derivative['mime'] !== 'image/png'
            || $derivative['bytes'] < 1 || $derivative['bytes'] > self::MAX_SERVED_BYTES
            || $derivative['width'] < 1 || $derivative['width'] > self::MAX_SERVED_DIMENSION
            || $derivative['height'] < 1 || $derivative['height'] > self::MAX_SERVED_DIMENSION
            || $permissions === false || ($permissions & 0777) !== 0600
            || !is_string($contents) || strlen($contents) !== $derivative['bytes']
            || !$this->hasExactContainer($contents, 'image/png')
            || $this->containsActivePayload($contents)
        ) {
            throw new MediaRejected('The safe image derivative failed verification.');
        }
    }

    private function validatePrivateRoot(string $root): string
    {
        if (!str_starts_with($root, '/') || !is_dir($root) || is_link($root)) {
            throw new RuntimeException('The private media root is unavailable.');
        }
        $canonical = realpath($root);
        $permissions = fileperms($root);
        $repository = realpath(dirname(__DIR__, 2));
        if ($canonical === false || $canonical !== $root || $permissions === false
            || ($permissions & 0777) !== 0700 || !is_readable($canonical) || !is_writable($canonical)
            || ($repository !== false
                && ($canonical === $repository || str_starts_with($canonical, $repository . '/')))
        ) {
            throw new RuntimeException('The private media root is unavailable.');
        }
        return $canonical;
    }

    private function privateDirectory(string $name): string
    {
        $path = $this->privateRoot . '/' . $name;
        if (is_link($path)) {
            throw new RuntimeException('The private media directory is unavailable.');
        }
        if (!file_exists($path) && !mkdir($path, 0700)) {
            throw new RuntimeException('The private media directory could not be created.');
        }
        $canonical = realpath($path);
        if ($canonical !== $path || is_link($path) || !is_dir($path)
        ) {
            throw new RuntimeException('The private media directory is unavailable.');
        }
        chmod($path, 0700);
        $permissions = fileperms($path);
        if ($permissions === false || ($permissions & 0777) !== 0700) {
            throw new RuntimeException('The private media directory is unavailable.');
        }
        return $path;
    }

    /** @return array{public_id: string, original_path: string, served_path: string, handle: resource} */
    private function allocateOriginal(string $originalDirectory, string $servedDirectory): array
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $publicId = bin2hex(random_bytes(16));
            $originalPath = $originalDirectory . '/' . $publicId . '.bin';
            $servedPath = $servedDirectory . '/' . $publicId . '.png';
            if (file_exists($servedPath) || is_link($servedPath)) {
                continue;
            }
            $handle = @fopen($originalPath, 'x+b');
            if (is_resource($handle)) {
                chmod($originalPath, 0600);
                return [
                    'public_id' => $publicId,
                    'original_path' => $originalPath,
                    'served_path' => $servedPath,
                    'handle' => $handle,
                ];
            }
        }
        throw new RuntimeException('A collision-safe image name could not be allocated.');
    }

    private function removeNewFile(string $path): void
    {
        if (is_file($path) && !is_link($path)
            && str_starts_with($path, $this->privateRoot . '/')
        ) {
            unlink($path);
        }
    }
}
