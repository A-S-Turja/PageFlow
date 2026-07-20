<?php

declare(strict_types=1);

namespace PageFlow\User;

use PageFlow\Validation\ErrorBag;
use PageFlow\Validation\ProfileUpdateValidator;
use PDO;
use RuntimeException;

final class ProfileUpdateService
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $files
     * @return array{errors: ErrorBag, input: array{name: string, phone: string, address: string}}
     */
    public function updateProfile(int $userId, array $input, array $files = []): array
    {
        $validated = ProfileUpdateValidator::profile($input, $files);
        if ($validated['errors']->any()) {
            return ['errors' => $validated['errors'], 'input' => $validated['values']];
        }

        $statement = $this->database->prepare(
            'UPDATE users SET name = :name, phone = :phone, address = :address WHERE id = :id'
        );
        $statement->execute([
            'name' => $validated['values']['name'],
            'phone' => $validated['values']['phone'],
            'address' => $validated['values']['address'],
            'id' => $userId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('The authenticated profile no longer exists.');
        }

        return ['errors' => $validated['errors'], 'input' => $validated['values']];
    }

    /** @param array<string, mixed> $input */
    public function changePassword(int $userId, array $input): ErrorBag
    {
        $validated = ProfileUpdateValidator::password($input);
        $errors = $validated['errors'];
        if ($errors->any()) {
            return $errors;
        }

        $statement = $this->database->prepare(
            'SELECT password FROM users WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $userId]);
        $currentHash = $statement->fetchColumn();
        $currentPassword = $validated['values']['current_password'];
        $newPassword = $validated['values']['new_password'];

        if (!is_string($currentHash) || !password_verify($currentPassword, $currentHash)) {
            $errors->add('current_password', 'The current password is incorrect.');
            return $errors;
        }
        if (password_verify($newPassword, $currentHash)) {
            $errors->add('new_password', 'Choose a password different from your current password.');
            return $errors;
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        if (!is_string($newHash)) {
            throw new RuntimeException('Password hashing failed.');
        }

        $statement = $this->database->prepare(
            'UPDATE users SET password = :password, auth_version = auth_version + 1 '
            . 'WHERE id = :id AND password = :current_password_hash'
        );
        $statement->execute([
            'password' => $newHash,
            'id' => $userId,
            'current_password_hash' => $currentHash,
        ]);
        if ($statement->rowCount() !== 1) {
            $errors->add(
                'current_password',
                'Your account changed during this request. Please try again.'
            );
        }

        return $errors;
    }
}
