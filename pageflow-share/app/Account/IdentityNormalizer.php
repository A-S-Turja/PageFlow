<?php

declare(strict_types=1);

namespace PageFlow\Account;

final class IdentityNormalizer
{
    public const MAX_NAME_BYTES = 120;
    public const MAX_USERNAME_BYTES = 64;
    public const MAX_EMAIL_BYTES = 254;
    public const MAX_PHONE_BYTES = 50;
    public const MAX_ADDRESS_BYTES = 500;
    public const MIN_PASSWORD_BYTES = 12;
    public const MAX_PASSWORD_BYTES = 72;

    public static function username(mixed $value): string
    {
        if (!is_string($value)
            || str_contains($value, "\0")
            || preg_match('//u', $value) !== 1
        ) {
            throw new AccountProvisioningRejected('Enter a valid username.');
        }

        $normalized = strtolower(trim($value));
        if (strlen($normalized) < 3
            || strlen($normalized) > self::MAX_USERNAME_BYTES
            || preg_match('/^[a-z0-9][a-z0-9._-]{2,63}$/D', $normalized) !== 1
        ) {
            throw new AccountProvisioningRejected(
                'Use 3–64 letters, numbers, dots, dashes, or underscores for the username.'
            );
        }

        return $normalized;
    }

    public static function email(mixed $value): string
    {
        if (!is_string($value)
            || str_contains($value, "\0")
            || preg_match('//u', $value) !== 1
        ) {
            throw new AccountProvisioningRejected('Enter a valid email address.');
        }

        $normalized = strtolower(trim($value));
        if ($normalized === ''
            || strlen($normalized) > self::MAX_EMAIL_BYTES
            || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw new AccountProvisioningRejected('Enter a valid email address.');
        }

        return $normalized;
    }

    public static function requiredText(mixed $value, int $maximumBytes, string $message): string
    {
        $normalized = self::optionalText($value, $maximumBytes, $message);
        if ($normalized === '') {
            throw new AccountProvisioningRejected($message);
        }

        return $normalized;
    }

    public static function optionalText(mixed $value, int $maximumBytes, string $message): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)
            || str_contains($value, "\0")
            || preg_match('//u', $value) !== 1
            || strlen($value) > $maximumBytes
        ) {
            throw new AccountProvisioningRejected($message);
        }

        return trim($value);
    }

    public static function password(
        #[\SensitiveParameter] mixed $password,
        #[\SensitiveParameter] mixed $confirmation
    ): string {
        if (!is_string($password)
            || !is_string($confirmation)
            || !hash_equals($password, $confirmation)
            || strlen($password) < self::MIN_PASSWORD_BYTES
            || strlen($password) > self::MAX_PASSWORD_BYTES
            || str_contains($password, "\0")
        ) {
            throw new AccountProvisioningRejected(
                'Use a 12–72 byte password and enter the same confirmation.'
            );
        }

        return $password;
    }

    private function __construct()
    {
    }
}
