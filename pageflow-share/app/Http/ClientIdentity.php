<?php

declare(strict_types=1);

namespace PageFlow\Http;

use RuntimeException;

/**
 * Produce the limiter's client subject solely from the web server peer.
 * Forwarded headers are intentionally outside this trust boundary.
 */
final class ClientIdentity
{
    /** @param array<string, mixed> $server */
    public static function fromServer(array $server): string
    {
        $candidate = $server['REMOTE_ADDR'] ?? null;
        if (!is_string($candidate) || $candidate === '' || strlen($candidate) > 45
            || trim($candidate) !== $candidate || str_contains($candidate, "\0")
            || filter_var($candidate, FILTER_VALIDATE_IP) === false
        ) {
            throw new RuntimeException('The request client identity is unavailable.');
        }

        $packed = @inet_pton($candidate);
        if (!is_string($packed) || !in_array(strlen($packed), [4, 16], true)) {
            throw new RuntimeException('The request client identity is unavailable.');
        }
        $canonical = inet_ntop($packed);
        if (!is_string($canonical)) {
            throw new RuntimeException('The request client identity is unavailable.');
        }

        $family = strlen($packed) === 4 ? 'ipv4' : 'ipv6';
        return 'remote-' . $family . ':' . strtolower($canonical);
    }

    public static function current(): string
    {
        return self::fromServer($_SERVER);
    }
}
