<?php

declare(strict_types=1);

namespace PageFlow\Http;

use InvalidArgumentException;

final class LocalUrl
{
    public static function isValid(mixed $url): bool
    {
        if (!is_string($url) || $url === '' || strlen($url) > 2048) {
            return false;
        }

        $candidate = $url;
        $fullyDecoded = false;
        for ($iteration = 0; $iteration < 5; $iteration++) {
            if (preg_match('/[\x00-\x20\x7f]/', $candidate) === 1
                || str_contains($candidate, '\\')
                || str_starts_with($candidate, '//')
                || preg_match('/^[a-z][a-z0-9+.-]*:/i', $candidate) === 1
            ) {
                return false;
            }

            $decoded = rawurldecode($candidate);
            if ($decoded === $candidate) {
                $fullyDecoded = true;
                break;
            }
            $candidate = $decoded;
        }

        // Refuse input that still changes after the bounded decode pass. This
        // avoids accepting a dangerous prefix hidden under arbitrary nesting.
        if (!$fullyDecoded && rawurldecode($candidate) !== $candidate) {
            return false;
        }

        if (preg_match('/[\x00-\x20\x7f]/', $candidate) === 1
            || str_contains($candidate, '\\')
            || str_starts_with($candidate, '//')
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $candidate) === 1
        ) {
            return false;
        }

        foreach ([$url, $candidate] as $version) {
            $parts = parse_url($version);
            if ($parts === false
                || isset($parts['scheme'])
                || isset($parts['host'])
                || isset($parts['port'])
                || isset($parts['user'])
                || isset($parts['pass'])
            ) {
                return false;
            }

            $path = rawurldecode((string) ($parts['path'] ?? ''));
            foreach (explode('/', $path) as $segment) {
                if ($segment === '.' || $segment === '..') {
                    return false;
                }
            }
        }

        return true;
    }

    public static function require(string $url): string
    {
        if (!self::isValid($url)) {
            throw new InvalidArgumentException('The local URL is invalid.');
        }

        return $url;
    }

    public static function withFallback(mixed $url, string $fallback = 'index.php'): string
    {
        self::require($fallback);

        return self::isValid($url) ? $url : $fallback;
    }
}
