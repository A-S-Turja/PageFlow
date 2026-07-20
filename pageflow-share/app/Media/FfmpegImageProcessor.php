<?php

declare(strict_types=1);

namespace PageFlow\Media;

use RuntimeException;

final class FfmpegImageProcessor implements ImageProcessor
{
    /** @var array<string, string> */
    private const INPUT_DEMUXERS = [
        'image/jpeg' => 'mjpeg',
        'image/png' => 'png_pipe',
        'image/webp' => 'webp_pipe',
    ];

    private const PROCESS_TIMEOUT_SECONDS = 12.0;
    private const STDERR_LIMIT = 65536;
    private const MAX_OUTPUT_BYTES = 15728640;

    private readonly ?string $binary;

    /** @var array{available: bool, backend: string, input_mimes: list<string>, output_mime: string, reason: string} */
    private readonly array $detectedCapability;

    public function __construct(?string $binary = null)
    {
        $this->binary = $this->resolveBinary($binary);
        $this->detectedCapability = $this->detectCapability();
    }

    public function capability(): array
    {
        return $this->detectedCapability;
    }

    public function reencode(
        string $sourcePath,
        string $sourceMime,
        string $destinationPath,
        int $maximumWidth,
        int $maximumHeight
    ): array {
        if (!$this->detectedCapability['available'] || $this->binary === null) {
            throw new MediaUnavailable('Safe image decoding and re-encoding are unavailable.');
        }
        if (!array_key_exists($sourceMime, self::INPUT_DEMUXERS)
            || !in_array($sourceMime, $this->detectedCapability['input_mimes'], true)
        ) {
            throw new MediaRejected('The uploaded image type is unavailable.');
        }
        if ($maximumWidth < 1 || $maximumWidth > 4096
            || $maximumHeight < 1 || $maximumHeight > 4096
            || !str_starts_with($sourcePath, '/')
            || !str_starts_with($destinationPath, '/')
            || !is_file($sourcePath) || is_link($sourcePath) || file_exists($destinationPath)
        ) {
            throw new MediaRejected('The image-processing request is invalid.');
        }

        $filter = "scale=w='min(iw,{$maximumWidth})':h='min(ih,{$maximumHeight})'"
            . ':force_original_aspect_ratio=decrease';
        $command = [
            $this->binary,
            '-nostdin',
            '-hide_banner',
            '-loglevel', 'error',
            '-xerror',
            '-n',
            '-protocol_whitelist', 'file,pipe',
            '-f', self::INPUT_DEMUXERS[$sourceMime],
            '-i', $sourcePath,
            '-map_metadata', '-1',
            '-map_chapters', '-1',
            '-frames:v', '1',
            '-vf', $filter,
            '-c:v', 'png',
            '-pix_fmt', 'rgba',
            '-threads', '1',
            '-filter_threads', '1',
            '-fs', (string) self::MAX_OUTPUT_BYTES,
            '-f', 'image2',
            $destinationPath,
        ];
        $result = $this->run($command, self::PROCESS_TIMEOUT_SECONDS);
        if ($result['exit_code'] !== 0 || !is_file($destinationPath) || is_link($destinationPath)) {
            if (is_file($destinationPath) && !is_link($destinationPath)) {
                unlink($destinationPath);
            }
            throw new MediaRejected('The image could not be decoded safely.');
        }
        chmod($destinationPath, 0600);
        $size = filesize($destinationPath);
        $dimensions = @getimagesize($destinationPath);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($destinationPath);
        if (!is_int($size) || $size < 1 || $size > self::MAX_OUTPUT_BYTES || !is_array($dimensions)
            || !is_string($mime) || $mime !== 'image/png'
        ) {
            unlink($destinationPath);
            throw new MediaRejected('The safe image derivative is invalid.');
        }

        return [
            'width' => (int) $dimensions[0],
            'height' => (int) $dimensions[1],
            'bytes' => $size,
            'mime' => 'image/png',
        ];
    }

    private function resolveBinary(?string $requested): ?string
    {
        $candidates = $requested === null ? ['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'] : [$requested];
        foreach ($candidates as $candidate) {
            if (!str_starts_with($candidate, '/') || !is_file($candidate) || is_link($candidate)
                || !is_executable($candidate)
            ) {
                continue;
            }
            $canonical = realpath($candidate);
            if ($canonical !== false && $canonical === $candidate) {
                return $canonical;
            }
        }
        return null;
    }

    /**
     * @return array{available: bool, backend: string, input_mimes: list<string>, output_mime: string, reason: string}
     */
    private function detectCapability(): array
    {
        $base = [
            'available' => false,
            'backend' => 'ffmpeg',
            'input_mimes' => [],
            'output_mime' => 'image/png',
            'reason' => 'FFmpeg is not installed at an approved canonical path.',
        ];
        if ($this->binary === null || !function_exists('proc_open')) {
            return $base;
        }
        $version = $this->run([$this->binary, '-hide_banner', '-version'], 3.0);
        $encoder = $this->run([$this->binary, '-hide_banner', '-h', 'encoder=png'], 3.0);
        if ($version['exit_code'] !== 0 || $encoder['exit_code'] !== 0
            || !str_contains($encoder['stdout'] . $encoder['stderr'], 'Encoder png')
        ) {
            $base['reason'] = 'FFmpeg lacks the required PNG encoder.';
            return $base;
        }

        $supported = [];
        foreach (['image/jpeg' => 'mjpeg', 'image/png' => 'png', 'image/webp' => 'webp'] as $mime => $decoder) {
            $decoderProbe = $this->run([$this->binary, '-hide_banner', '-h', 'decoder=' . $decoder], 3.0);
            $demuxer = self::INPUT_DEMUXERS[$mime];
            $demuxerProbe = $this->run([$this->binary, '-hide_banner', '-h', 'demuxer=' . $demuxer], 3.0);
            if ($decoderProbe['exit_code'] === 0 && $demuxerProbe['exit_code'] === 0
                && str_contains($decoderProbe['stdout'] . $decoderProbe['stderr'], 'Decoder ' . $decoder)
                && str_contains($demuxerProbe['stdout'] . $demuxerProbe['stderr'], 'Demuxer ' . $demuxer)
            ) {
                $supported[] = $mime;
            }
        }
        if ($supported === []) {
            $base['reason'] = 'FFmpeg lacks an approved still-image decoder.';
            return $base;
        }
        return [
            'available' => true,
            'backend' => 'ffmpeg',
            'input_mimes' => $supported,
            'output_mime' => 'image/png',
            'reason' => '',
        ];
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private function run(array $command, float $timeoutSeconds): array
    {
        if ($command === [] || !is_string($command[0]) || !str_starts_with($command[0], '/')) {
            throw new RuntimeException('The media process command is invalid.');
        }
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            null,
            ['PATH' => '/usr/bin:/bin', 'LC_ALL' => 'C'],
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            return ['exit_code' => 127, 'stdout' => '', 'stderr' => 'unavailable'];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;
        $exitCode = -1;
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (strlen($stdout) > self::STDERR_LIMIT) {
                $stdout = substr($stdout, 0, self::STDERR_LIMIT);
            }
            if (strlen($stderr) > self::STDERR_LIMIT) {
                $stderr = substr($stderr, 0, self::STDERR_LIMIT);
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                $exitCode = 124;
                break;
            }
            usleep(10000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closedCode = proc_close($process);
        if ($exitCode < 0 && $closedCode >= 0) {
            $exitCode = $closedCode;
        }
        return [
            'exit_code' => $exitCode,
            'stdout' => substr($stdout, 0, self::STDERR_LIMIT),
            'stderr' => substr($stderr, 0, self::STDERR_LIMIT),
        ];
    }
}
