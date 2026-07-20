<?php

declare(strict_types=1);

namespace PageFlow\Security;

use RuntimeException;

final class CsrfViolation extends RuntimeException
{
}

final class Csrf
{
    private const SECRET_KEY = '_pageflow_csrf_secret';

    public static function token(string $intent = 'default'): string
    {
        self::assertIntent($intent);
        $secret = self::secret();

        return self::base64UrlEncode(hash_hmac('sha256', $intent, $secret, true));
    }

    public static function validate(mixed $token, string $intent = 'default'): bool
    {
        if (!is_string($token) || strlen($token) !== 43) {
            return false;
        }

        self::assertIntent($intent);

        return hash_equals(self::token($intent), $token);
    }

    public static function requireValid(mixed $token, string $intent = 'default'): void
    {
        if (!self::validate($token, $intent)) {
            throw new CsrfViolation('The request token is invalid or expired.');
        }
    }

    public static function field(string $intent = 'default', string $name = '_token'): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/D', $name) !== 1) {
            throw new RuntimeException('The request-token field name is invalid.');
        }

        return '<input type="hidden" name="' . \e_attr($name)
            . '" value="' . \e_attr(self::token($intent)) . '">';
    }

    public static function rotate(): void
    {
        self::requireSession();
        $_SESSION[self::SECRET_KEY] = self::base64UrlEncode(random_bytes(32));
    }

    public static function forget(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION[self::SECRET_KEY]);
        }
    }

    private static function secret(): string
    {
        self::requireSession();
        $encoded = $_SESSION[self::SECRET_KEY] ?? null;
        if (!is_string($encoded)) {
            self::rotate();
            $encoded = $_SESSION[self::SECRET_KEY];
        }

        $secret = self::base64UrlDecode($encoded);
        if ($secret === false || strlen($secret) !== 32) {
            self::rotate();
            $secret = self::base64UrlDecode((string) $_SESSION[self::SECRET_KEY]);
        }

        if ($secret === false || strlen($secret) !== 32) {
            throw new RuntimeException('The request token could not be initialized.');
        }

        return $secret;
    }

    private static function assertIntent(string $intent): void
    {
        if ($intent === '' || strlen($intent) > 200
            || preg_match('/^[A-Za-z0-9:_.-]+$/D', $intent) !== 1
        ) {
            throw new RuntimeException('The request-token intent is invalid.');
        }
    }

    private static function requireSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException('The secure session has not been started.');
        }
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string|false
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            return false;
        }

        $padding = (4 - strlen($value) % 4) % 4;

        return base64_decode(strtr($value, '-_', '+/') . str_repeat('=', $padding), true);
    }
}
