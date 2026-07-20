<?php

declare(strict_types=1);

namespace PageFlow\Support;

use InvalidArgumentException;
use PageFlow\Validation\ErrorBag;
use RuntimeException;

final class Flash
{
    private const MESSAGE_KEY = '_pageflow_flash_messages';
    private const FORM_KEY = '_pageflow_flash_form';
    private const ALLOWED_TYPES = ['success', 'error', 'warning', 'info'];

    public static function add(string $type, string $message): void
    {
        self::requireSession();
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            throw new InvalidArgumentException('The flash-message type is invalid.');
        }

        $message = trim($message);
        if ($message === '' || strlen($message) > 4000) {
            throw new InvalidArgumentException('The flash message is invalid.');
        }

        $_SESSION[self::MESSAGE_KEY] ??= [];
        $_SESSION[self::MESSAGE_KEY][] = ['type' => $type, 'message' => $message];
    }

    /** @return list<array{type: string, message: string}> */
    public static function pull(): array
    {
        self::requireSession();
        $messages = $_SESSION[self::MESSAGE_KEY] ?? [];
        unset($_SESSION[self::MESSAGE_KEY]);

        if (!is_array($messages)) {
            return [];
        }

        return array_values(array_filter(
            $messages,
            static fn (mixed $message): bool => is_array($message)
                && isset($message['type'], $message['message'])
                && is_string($message['type'])
                && is_string($message['message'])
                && in_array($message['type'], self::ALLOWED_TYPES, true)
        ));
    }

    /**
     * Preserve validation state for one PRG request. Passwords, tokens, and
     * similarly sensitive fields are removed recursively and are never flashed.
     *
     * @param array<string, mixed> $input
     * @param list<string> $additionalSensitiveKeys
     */
    public static function putForm(
        ErrorBag $errors,
        array $input,
        array $additionalSensitiveKeys = []
    ): void {
        self::requireSession();
        $sensitiveKeys = array_map('strtolower', array_merge([
            'password',
            'password_confirmation',
            'current_password',
            'new_password',
            'confirm_password',
            '_token',
            'csrf_token',
        ], $additionalSensitiveKeys));

        $_SESSION[self::FORM_KEY] = [
            'errors' => $errors->all(),
            'input' => self::withoutSensitiveValues($input, $sensitiveKeys),
        ];
    }

    /** @return array{errors: ErrorBag, input: array<string, mixed>} */
    public static function pullForm(): array
    {
        self::requireSession();
        $form = $_SESSION[self::FORM_KEY] ?? [];
        unset($_SESSION[self::FORM_KEY]);

        $errors = is_array($form) && is_array($form['errors'] ?? null)
            ? new ErrorBag($form['errors'])
            : new ErrorBag();
        $input = is_array($form) && is_array($form['input'] ?? null)
            ? $form['input']
            : [];

        return ['errors' => $errors, 'input' => $input];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $sensitiveKeys
     * @return array<string, mixed>
     */
    private static function withoutSensitiveValues(array $input, array $sensitiveKeys): array
    {
        $filtered = [];
        foreach ($input as $key => $value) {
            $normalizedKey = strtolower((string) $key);
            if (in_array($normalizedKey, $sensitiveKeys, true)
                || str_contains($normalizedKey, 'password')
                || str_contains($normalizedKey, 'token')
                || str_contains($normalizedKey, 'secret')
            ) {
                continue;
            }
            $filtered[$key] = is_array($value)
                ? self::withoutSensitiveValues($value, $sensitiveKeys)
                : $value;
        }

        return $filtered;
    }

    private static function requireSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException('The secure session has not been started.');
        }
    }
}
