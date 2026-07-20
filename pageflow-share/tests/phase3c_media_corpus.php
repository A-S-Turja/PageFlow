<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/Media/MediaRejected.php';
require_once $root . '/app/Media/MediaUnavailable.php';
require_once $root . '/app/Media/UploadFileVerifier.php';
require_once $root . '/app/Media/NativeUploadFileVerifier.php';
require_once $root . '/app/Media/ImageProcessor.php';
require_once $root . '/app/Media/StoredImage.php';
require_once $root . '/app/Media/FfmpegImageProcessor.php';
require_once $root . '/app/Media/ImageUploadService.php';

use PageFlow\Media\FfmpegImageProcessor;
use PageFlow\Media\ImageProcessor;
use PageFlow\Media\ImageUploadService;
use PageFlow\Media\MediaRejected;
use PageFlow\Media\MediaUnavailable;
use PageFlow\Media\UploadFileVerifier;

$passes = [];
$failures = [];
$check = static function (bool $condition, string $description) use (&$passes, &$failures): void {
    if ($condition) {
        $passes[] = $description;
    } else {
        $failures[] = $description;
    }
};

$testRoot = sys_get_temp_dir() . '/pageflow-phase3c-media-' . bin2hex(random_bytes(8));
$uploadDirectory = $testRoot . '/uploads';
$mediaRoot = $testRoot . '/private-media';
if (!mkdir($testRoot, 0700) || !mkdir($uploadDirectory, 0700) || !mkdir($mediaRoot, 0700)) {
    throw new RuntimeException('Could not create the disposable Phase 3C media fixture.');
}
chmod($testRoot, 0700);
chmod($uploadDirectory, 0700);
chmod($mediaRoot, 0700);

$removeTree = static function (string $path) use (&$removeTree, $testRoot): void {
    if ($path !== $testRoot && !str_starts_with($path, $testRoot . '/')) {
        throw new RuntimeException('Refusing to remove a path outside the disposable media fixture.');
    }
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    $entries = scandir($path);
    if (!is_array($entries)) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $removeTree($path . '/' . $entry);
        }
    }
    rmdir($path);
};
register_shutdown_function(static function () use ($removeTree, $testRoot): void {
    $removeTree($testRoot);
});

$writeFixture = static function (string $name, string $contents) use ($uploadDirectory): string {
    $path = $uploadDirectory . '/' . $name;
    if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
        throw new RuntimeException('Could not write a disposable media corpus file.');
    }
    chmod($path, 0600);
    return $path;
};
$upload = static function (string $path, string $clientName, int $error = UPLOAD_ERR_OK): array {
    $size = filesize($path);
    return [
        'error' => $error,
        'tmp_name' => $path,
        'name' => $clientName,
        'size' => is_int($size) ? $size : 0,
        'type' => 'application/octet-stream',
    ];
};

$pngChunk = static function (string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
};
$compressedPixel = gzcompress("\x00\xFF\x00\x00\xFF", 9);
if (!is_string($compressedPixel)) {
    throw new RuntimeException('The embedded PNG pixel could not be compressed.');
}
$validPng = "\x89PNG\r\n\x1A\n"
    . $pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
    . $pngChunk('IDAT', $compressedPixel)
    . $pngChunk('IEND', '');
$validPath = $writeFixture('valid-source.png', $validPng);

$verifier = new class ($uploadDirectory) implements UploadFileVerifier {
    public function __construct(private readonly string $directory)
    {
    }

    public function isUploadedFile(string $path): bool
    {
        return is_file($path) && !is_link($path) && str_starts_with($path, $this->directory . '/');
    }
};
$processor = new FfmpegImageProcessor();
$capability = $processor->capability();
$check(
    $capability['available']
        && $capability['backend'] === 'ffmpeg'
        && $capability['output_mime'] === 'image/png'
        && $capability['input_mimes'] === ['image/jpeg', 'image/png', 'image/webp'],
    'host FFmpeg exposes the approved JPEG/PNG/WebP decode and PNG encode capability'
);
$check(!extension_loaded('gd') && !extension_loaded('imagick'), 'host confirms GD and Imagick are unavailable');

$service = new ImageUploadService($mediaRoot, $processor, $verifier);
$first = $service->store($upload($validPath, 'profile.png'), 'profile');
$second = $service->store($upload($validPath, 'author.png'), 'author');
$check(
    preg_match('/^[0-9a-f]{32}$/D', $first->publicId) === 1
        && preg_match('/^[0-9a-f]{32}$/D', $second->publicId) === 1
        && $first->publicId !== $second->publicId,
    'successful uploads receive distinct random opaque collision-safe identifiers'
);
$check(
    $first->originalStorageKey === 'originals/' . $first->publicId . '.bin'
        && $first->servedStorageKey === 'served/' . $first->publicId . '.png'
        && !str_contains($first->originalStorageKey, 'profile'),
    'private storage keys reveal neither client name nor original extension'
);
$firstOriginal = $mediaRoot . '/' . $first->originalStorageKey;
$firstServed = $mediaRoot . '/' . $first->servedStorageKey;
$check(
    is_file($firstOriginal) && is_file($firstServed)
        && ((fileperms($firstOriginal) ?: 0) & 0777) === 0600
        && ((fileperms($firstServed) ?: 0) & 0777) === 0600
        && ((fileperms(dirname($firstOriginal)) ?: 0) & 0777) === 0700
        && ((fileperms(dirname($firstServed)) ?: 0) & 0777) === 0700,
    'originals and derivatives remain in permission-private storage'
);
$servedContents = file_get_contents($firstServed);
$check(
    is_string($servedContents)
        && str_starts_with($servedContents, "\x89PNG\r\n\x1A\n")
        && !str_contains($servedContents, '<?')
        && $first->servedBytes === strlen($servedContents)
        && $first->width === 1 && $first->height === 1,
    'safe derivative is decoded, re-encoded and independently dimensioned as PNG'
);
$headers = $first->servedHeaders();
$check(
    $headers['Content-Type'] === 'image/png'
        && $headers['X-Content-Type-Options'] === 'nosniff'
        && $headers['Content-Disposition'] === 'inline; filename="' . $first->publicId . '.png"',
    'served image contract fixes PNG MIME, opaque filename and nosniff'
);

$expectRejected = static function (callable $operation, string $description) use ($check): void {
    $rejected = false;
    try {
        $operation();
    } catch (MediaRejected) {
        $rejected = true;
    }
    $check($rejected, $description);
};

$expectRejected(
    fn () => $service->store($upload($validPath, '../profile.png'), 'profile'),
    'path traversal in the client filename is rejected'
);
$expectRejected(
    fn () => $service->store($upload($validPath, 'profile.php.png'), 'profile'),
    'double-extension client filename is rejected'
);
$expectRejected(
    fn () => $service->store($upload($validPath, 'profile.jpg'), 'profile'),
    'extension and finfo MIME mismatch is rejected'
);
$expectRejected(
    fn () => $service->store($upload($validPath, 'profile.gif'), 'profile'),
    'unsupported client extension is rejected'
);
$expectRejected(
    fn () => $service->store($upload($validPath, 'profile.png', UPLOAD_ERR_PARTIAL), 'profile'),
    'partial PHP upload error is rejected before file handling'
);
$expectRejected(
    fn () => $service->store($upload($validPath, 'profile.png', UPLOAD_ERR_INI_SIZE), 'profile'),
    'PHP upload-size error is rejected before file handling'
);

$polyglotPath = $writeFixture('polyglot.png', $validPng . "<?php echo 'active'; ?>");
$expectRejected(
    fn () => $service->store($upload($polyglotPath, 'polyglot.png'), 'news'),
    'valid image with an appended active polyglot payload is rejected'
);

$corruptPng = substr($validPng, 0, 33) . substr($validPng, -12);
$corruptPath = $writeFixture('corrupt.png', $corruptPng);
$expectRejected(
    fn () => $service->store($upload($corruptPath, 'corrupt.png'), 'book_cover'),
    'header-shaped image with no decodable pixel stream is rejected'
);

$hugePng = $validPng;
$ihdrData = pack('NN', ImageUploadService::MAX_SOURCE_DIMENSION + 1, 1) . substr($hugePng, 24, 5);
$ihdrCrc = hex2bin(hash('crc32b', 'IHDR' . $ihdrData));
if (!is_string($ihdrCrc)) {
    throw new RuntimeException('Could not construct the dimension corpus fixture.');
}
$hugePng = substr($hugePng, 0, 16) . $ihdrData . $ihdrCrc . substr($hugePng, 33);
$hugeDimensionPath = $writeFixture('huge-dimension.png', $hugePng);
$expectRejected(
    fn () => $service->store($upload($hugeDimensionPath, 'huge-dimension.png'), 'profile'),
    'unsafe source dimensions are rejected before decoding'
);

$oversizePath = $uploadDirectory . '/oversize.png';
$oversizeHandle = fopen($oversizePath, 'x+b');
if (!is_resource($oversizeHandle)
    || !ftruncate($oversizeHandle, ImageUploadService::MAX_ORIGINAL_BYTES + 1)
) {
    throw new RuntimeException('Could not construct the oversize corpus fixture.');
}
fclose($oversizeHandle);
chmod($oversizePath, 0600);
$expectRejected(
    fn () => $service->store($upload($oversizePath, 'oversize.png'), 'profile'),
    'image exceeding the byte ceiling is rejected before MIME decoding'
);

$nativeService = new ImageUploadService($mediaRoot, $processor);
$expectRejected(
    fn () => $nativeService->store($upload($validPath, 'native.png'), 'profile'),
    'native upload boundary rejects a regular file that PHP did not receive as an upload'
);

$unavailableProcessor = new class implements ImageProcessor {
    public function capability(): array
    {
        return [
            'available' => false,
            'backend' => 'none',
            'input_mimes' => [],
            'output_mime' => 'image/png',
            'reason' => 'test capability unavailable',
        ];
    }

    public function reencode(
        string $sourcePath,
        string $sourceMime,
        string $destinationPath,
        int $maximumWidth,
        int $maximumHeight
    ): array {
        throw new RuntimeException('Unavailable processor must never be invoked.');
    }
};
$unavailableService = new ImageUploadService($mediaRoot, $unavailableProcessor, $verifier);
$unavailableRejected = false;
try {
    $unavailableService->store($upload($validPath, 'unavailable.png'), 'profile');
} catch (MediaUnavailable) {
    $unavailableRejected = true;
}
$check($unavailableRejected, 'missing safe decoder/re-encoder fails closed without fallback copy');

$mutablePath = $writeFixture('mutable.png', $validPng);
$mutatingProcessor = new class ($mutablePath) implements ImageProcessor {
    public function __construct(private readonly string $path)
    {
    }

    public function capability(): array
    {
        $contents = file_get_contents($this->path);
        if (!is_string($contents) || strlen($contents) < 41) {
            throw new RuntimeException('Could not mutate the copy-race fixture.');
        }
        $contents[40] = chr(ord($contents[40]) ^ 1);
        if (file_put_contents($this->path, $contents, LOCK_EX) !== strlen($contents)) {
            throw new RuntimeException('Could not mutate the copy-race fixture.');
        }
        return [
            'available' => true,
            'backend' => 'test-mutator',
            'input_mimes' => ['image/png'],
            'output_mime' => 'image/png',
            'reason' => '',
        ];
    }

    public function reencode(
        string $sourcePath,
        string $sourceMime,
        string $destinationPath,
        int $maximumWidth,
        int $maximumHeight
    ): array {
        throw new RuntimeException('A changed source must be rejected before image decoding.');
    }
};
$mutatingService = new ImageUploadService($mediaRoot, $mutatingProcessor, $verifier);
$expectRejected(
    fn () => $mutatingService->store($upload($mutablePath, 'mutable.png'), 'profile'),
    'same-length source mutation between validation and private copy is rejected by SHA-256'
);

$originalFiles = glob($mediaRoot . '/originals/*');
$servedFiles = glob($mediaRoot . '/served/*');
$check(
    is_array($originalFiles) && count($originalFiles) === 2
        && is_array($servedFiles) && count($servedFiles) === 2,
    'rejected corpus leaves no original or derivative residue and preserves successful files'
);

foreach ($passes as $description) {
    echo "PASS: {$description}\n";
}
if ($failures !== []) {
    foreach ($failures as $description) {
        fwrite(STDERR, "FAIL: {$description}\n");
    }
    exit(1);
}
echo 'Phase 3C media corpus passed: ' . count($passes) . " assertions.\n";
echo 'MEDIA_CAPABILITY=' . json_encode($capability, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
