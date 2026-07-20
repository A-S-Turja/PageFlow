<?php

declare(strict_types=1);

namespace PageFlow\Community;

use PageFlow\Security\AuthorizationDenied;
use PageFlow\Security\AuthorizationPolicy;
use PageFlow\Validation\ErrorBag;
use PDO;
use Throwable;

final class ContactService
{
    public const MAX_BRANCH_BYTES = 120;
    public const MAX_MESSAGE_BYTES = 2000;

    public function __construct(private readonly PDO $database)
    {
    }

    /** @return list<array<string, mixed>> */
    public function branches(): array
    {
        $statement = $this->database->query(
            'SELECT id, name, address, phone, email FROM branches ORDER BY id'
        );

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $authenticatedUser
     */
    public function send(
        array $authenticatedUser,
        mixed $branchInput,
        mixed $messageInput
    ): ErrorBag {
        $errors = new ErrorBag();
        $branch = is_string($branchInput) ? trim($branchInput) : '';
        $message = is_string($messageInput) ? trim($messageInput) : '';

        if ($branch === ''
            || strlen($branch) > self::MAX_BRANCH_BYTES
            || str_contains($branch, "\0")
        ) {
            $errors->add('branch', 'Choose an available branch.');
        }
        if ($message === ''
            || strlen($message) > self::MAX_MESSAGE_BYTES
            || str_contains($message, "\0")
        ) {
            $errors->add(
                'message',
                'Enter a message no longer than ' . self::MAX_MESSAGE_BYTES . ' bytes.'
            );
        }
        if ($errors->any()) {
            return $errors;
        }

        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;

            $freshUser = $this->freshActiveUser((int) ($authenticatedUser['id'] ?? 0));
            $branchStatement = $this->database->prepare(
                'SELECT name FROM branches WHERE name = :name LIMIT 1'
            );
            $branchStatement->execute(['name' => $branch]);
            $canonicalBranch = $branchStatement->fetchColumn();
            if (!is_string($canonicalBranch)) {
                $errors->add('branch', 'Choose an available branch.');
                $this->database->exec('ROLLBACK');
                $transactionStarted = false;
                return $errors;
            }

            $statement = $this->database->prepare(
                'INSERT INTO messages (user_id, user_name, branch, message) '
                . 'VALUES (:user_id, :user_name, :branch, :message)'
            );
            $statement->execute([
                'user_id' => (int) $freshUser['id'],
                'user_name' => (string) ($freshUser['name'] ?? ''),
                'branch' => $canonicalBranch,
                'message' => $message,
            ]);

            $this->database->exec('COMMIT');
            $transactionStarted = false;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }

        return $errors;
    }

    /** @return list<array<string, mixed>> */
    public function inboxFor(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        $statement = $this->database->prepare(
            'SELECT id, branch, message, replied_message, replied, created_at '
            . 'FROM messages WHERE user_id = :user_id '
            . 'ORDER BY created_at DESC, id DESC LIMIT 100'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    private function freshActiveUser(int $userId): array
    {
        if ($userId < 1) {
            throw new AuthorizationDenied('An active account is required.');
        }

        $statement = $this->database->prepare(
            'SELECT id, name, role, account_status FROM users WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $userId]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user)
            || !AuthorizationPolicy::isActive($user)
            || !in_array($user['role'] ?? null, [
                AuthorizationPolicy::USER_ROLE,
                AuthorizationPolicy::ADMIN_ROLE,
            ], true)
        ) {
            throw new AuthorizationDenied('An active account is required.');
        }

        $user['id'] = (int) $user['id'];
        return $user;
    }
}
