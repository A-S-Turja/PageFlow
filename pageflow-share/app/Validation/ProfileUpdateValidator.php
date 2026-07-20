<?php

declare(strict_types=1);

namespace PageFlow\Validation;

final class ProfileUpdateValidator
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $files
     * @return array{errors: ErrorBag, values: array{name: string, phone: string, address: string}}
     */
    public static function profile(array $input, array $files = []): array
    {
        $errors = new ErrorBag();
        $name = self::text($input, 'name', $errors, true);
        $phone = self::text($input, 'phone', $errors, true);
        $address = self::text($input, 'address', $errors, true);

        if ($name === '' || strlen($name) > 120) {
            $errors->add('name', 'Enter a name no longer than 120 characters.');
        }
        if (strlen($phone) > 50) {
            $errors->add('phone', 'Enter a phone number no longer than 50 characters.');
        }
        if (strlen($address) > 500) {
            $errors->add('address', 'Enter an address no longer than 500 characters.');
        }

        if (array_key_exists('photo', $input)
            || array_key_exists('photo_url', $input)
            || self::uploadAttempted($files)
        ) {
            $errors->add('photo', 'Profile image changes are temporarily unavailable.');
        }

        return [
            'errors' => $errors,
            'values' => [
                'name' => self::boundedValue($name, 120),
                'phone' => self::boundedValue($phone, 50),
                'address' => self::boundedValue($address, 500),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     errors: ErrorBag,
     *     values: array{current_password: string, new_password: string, confirm_password: string}
     * }
     */
    public static function password(array $input): array
    {
        $errors = new ErrorBag();
        $currentPassword = self::secret($input, 'current_password', $errors, 4096);
        $newPassword = self::secret($input, 'new_password', $errors, 72);
        $confirmation = self::secret($input, 'confirm_password', $errors, 72);

        if ($currentPassword === '') {
            $errors->add('current_password', 'Enter your current password.');
        }
        if (strlen($newPassword) < 12 || strlen($newPassword) > 72) {
            $errors->add('new_password', 'Use a new password between 12 and 72 bytes.');
        }
        if ($newPassword !== $confirmation) {
            $errors->add('confirm_password', 'The new-password confirmation does not match.');
        }

        return [
            'errors' => $errors,
            'values' => [
                'current_password' => $currentPassword,
                'new_password' => $newPassword,
                'confirm_password' => $confirmation,
            ],
        ];
    }

    /** @param array<string, mixed> $input */
    private static function text(
        array $input,
        string $field,
        ErrorBag $errors,
        bool $trim
    ): string {
        $value = $input[$field] ?? '';
        if (!is_string($value)
            || str_contains($value, "\0")
            || preg_match('//u', $value) !== 1
        ) {
            $errors->add($field, 'Enter valid text for this field.');
            return '';
        }

        return $trim ? trim($value) : $value;
    }

    /** @param array<string, mixed> $input */
    private static function secret(
        array $input,
        string $field,
        ErrorBag $errors,
        int $maximumBytes
    ): string {
        $value = $input[$field] ?? '';
        if (!is_string($value)
            || str_contains($value, "\0")
            || strlen($value) > $maximumBytes
        ) {
            $errors->add($field, 'Enter a valid password value.');
            return '';
        }

        return $value;
    }

    private static function boundedValue(string $value, int $maximumBytes): string
    {
        return strlen($value) <= $maximumBytes ? $value : '';
    }

    /** @param array<string, mixed> $files */
    private static function uploadAttempted(array $files): bool
    {
        foreach ($files as $file) {
            if (!is_array($file) || !array_key_exists('error', $file)) {
                return true;
            }
            if (self::uploadErrorIndicatesAttempt($file['error'])) {
                return true;
            }
        }

        return false;
    }

    private static function uploadErrorIndicatesAttempt(mixed $error): bool
    {
        if (is_array($error)) {
            foreach ($error as $nestedError) {
                if (self::uploadErrorIndicatesAttempt($nestedError)) {
                    return true;
                }
            }
            return false;
        }

        return filter_var($error, FILTER_VALIDATE_INT) === false
            || (int) $error !== UPLOAD_ERR_NO_FILE;
    }
}
