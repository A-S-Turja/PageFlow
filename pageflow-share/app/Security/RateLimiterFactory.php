<?php

declare(strict_types=1);

namespace PageFlow\Security;

use PDO;
use RuntimeException;

/**
 * Build the shared limiter without placing its deployment-private HMAC key in
 * source, process arguments, SQLite, or a PHP configuration value.
 */
final class RateLimiterFactory
{
    public const MIN_SECRET_BYTES = 32;
    public const MAX_SECRET_BYTES = 4096;

    public static function fromRuntime(PDO $database): RateLimiter
    {
        $path = \pageflow_config_string(
            'rate_limit_secret_path',
            'PAGEFLOW_RATE_LIMIT_SECRET_PATH'
        );
        if ($path === null) {
            throw new RuntimeException('The rate-limit secret file is not configured.');
        }

        return self::fromSecretFile($database, $path);
    }

    public static function fromSecretFile(PDO $database, string $path): RateLimiter
    {
        return new RateLimiter($database, self::readSecret($path));
    }

    private static function readSecret(string $path): string
    {
        if ($path === '' || strlen($path) > 4096 || str_contains($path, "\0")
            || str_contains($path, "\r") || str_contains($path, "\n")
            || !\pageflow_is_absolute_path($path) || is_link($path) || !is_file($path)
        ) {
            throw new RuntimeException('The rate-limit secret file is unavailable.');
        }

        $canonical = realpath($path);
        $parent = dirname($path);
        $canonicalParent = realpath($parent);
        clearstatcache(true, $path);
        clearstatcache(true, $parent);
        $permissions = fileperms($path);
        $parentPermissions = fileperms($parent);
        $owner = fileowner($path);
        $parentOwner = fileowner($parent);
        $size = filesize($path);
        $pathStat = lstat($path);
        if ($canonical === false || !hash_equals($path, $canonical)
            || \pageflow_path_is_in_repository($canonical)
            || is_link($parent) || !is_dir($parent)
            || $canonicalParent === false || !hash_equals($parent, $canonicalParent)
            || !is_readable($path)
            || $permissions === false || ($permissions & 0777) !== 0600
            || !is_readable($parent) || !is_executable($parent)
            || $parentPermissions === false || ($parentPermissions & 0777) !== 0700
            || $owner === false || $parentOwner === false || $owner !== $parentOwner
            || !is_int($size) || $size < self::MIN_SECRET_BYTES || $size > self::MAX_SECRET_BYTES
            || !is_array($pathStat) || (($pathStat['mode'] ?? 0) & 0170000) !== 0100000
        ) {
            throw new RuntimeException('The rate-limit secret file is unavailable.');
        }

        $stream = fopen($canonical, 'rb');
        if (!is_resource($stream)) {
            throw new RuntimeException('The rate-limit secret file is unavailable.');
        }

        $locked = false;
        try {
            $locked = flock($stream, LOCK_SH);
            $openStat = fstat($stream);
            $secret = $locked
                ? stream_get_contents($stream, self::MAX_SECRET_BYTES + 1)
                : false;
            $finalOpenStat = fstat($stream);
        } finally {
            if ($locked) {
                flock($stream, LOCK_UN);
            }
            fclose($stream);
        }

        clearstatcache(true, $canonical);
        $finalPathStat = lstat($canonical);
        if (!is_array($openStat) || !is_array($finalOpenStat) || !is_array($finalPathStat)
            || !is_string($secret)
            || !self::sameFile($pathStat, $openStat)
            || !self::sameFile($openStat, $finalOpenStat)
            || !self::sameFile($finalOpenStat, $finalPathStat)
            || (($openStat['mode'] ?? 0) & 0170000) !== 0100000
            || (($openStat['mode'] ?? 0) & 0777) !== 0600
            || (($finalPathStat['mode'] ?? 0) & 0170000) !== 0100000
            || (($finalPathStat['mode'] ?? 0) & 0777) !== 0600
            || ($finalPathStat['uid'] ?? null) !== $owner
            || ($openStat['size'] ?? -1) !== $size
            || ($finalOpenStat['size'] ?? -1) !== $size
            || ($finalPathStat['size'] ?? -1) !== $size
            || strlen($secret) !== $size
        ) {
            throw new RuntimeException('The rate-limit secret file changed while it was read.');
        }

        if (str_ends_with($secret, "\n") || str_ends_with($secret, "\r")
            || count(array_unique(str_split($secret))) < 12
        ) {
            throw new RuntimeException('The rate-limit secret material is invalid.');
        }

        return $secret;
    }

    /** @param array<string|int, mixed> $left @param array<string|int, mixed> $right */
    private static function sameFile(array $left, array $right): bool
    {
        return isset($left['dev'], $left['ino'], $right['dev'], $right['ino'])
            && $left['dev'] === $right['dev']
            && $left['ino'] === $right['ino'];
    }
}
