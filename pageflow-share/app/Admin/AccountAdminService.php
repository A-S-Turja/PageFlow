<?php

declare(strict_types=1);

namespace PageFlow\Admin;

use PageFlow\Account\AccountProvisioningRejected;
use PageFlow\Account\IdentityNormalizer;
use PageFlow\Audit\AuditLogger;
use PageFlow\Validation\ErrorBag;
use PDO;

final class AccountAdminService
{
    public const MAX_NAME_BYTES = 120;
    public const MAX_USERNAME_BYTES = 64;
    public const MAX_EMAIL_BYTES = 254;
    public const MAX_PHONE_BYTES = 50;
    public const MAX_ADDRESS_BYTES = 500;
    public const MAX_REPLY_BYTES = 2000;
    public const PAGE_SIZE = 20;

    private readonly AdminMutationExecutor $executor;

    public function __construct(private readonly PDO $database)
    {
        $this->executor = new AdminMutationExecutor($database);
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function ordinaryUsers(string $search, string $status, int $page): array
    {
        $search = $this->boundedSearch($search);
        $status = in_array($status, ['active', 'disabled', 'locked'], true) ? $status : '';
        $page = max(1, $page);
        $where = ["role = 'user'"];
        $parameters = [];
        if ($search !== '') {
            $where[] = '(name LIKE :search ESCAPE \'\\\' '
                . 'OR username LIKE :search ESCAPE \'\\\' '
                . 'OR email LIKE :search ESCAPE \'\\\' '
                . 'OR CAST(id AS TEXT) = :exact_id)';
            $parameters['search'] = '%' . $this->escapeLike($search) . '%';
            $parameters['exact_id'] = ctype_digit($search) ? $search : '';
        }
        if ($status !== '') {
            $where[] = 'account_status = :status';
            $parameters['status'] = $status;
        }

        $whereSql = implode(' AND ', $where);
        $count = $this->database->prepare('SELECT COUNT(*) FROM users WHERE ' . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($page, $pages);

        $statement = $this->database->prepare(
            'SELECT id, name, username, email, phone, address, photo, unique_id, rating, role, account_status '
            . 'FROM users WHERE ' . $whereSql . ' ORDER BY id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', self::PAGE_SIZE, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        $statement->execute();

        return [
            'rows' => $statement->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /** @return array<string, mixed>|null */
    public function ordinaryUser(int $userId): ?array
    {
        if ($userId < 1) {
            return null;
        }

        $statement = $this->database->prepare(
            "SELECT id, name, username, email, phone, address, photo, unique_id, rating, role, account_status "
            . "FROM users WHERE id = :id AND role = 'user' LIMIT 1"
        );
        $statement->execute(['id' => $userId]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($user) ? $user : null;
    }

    /** @return list<array<string, mixed>> */
    public function administrators(string $search): array
    {
        $search = $this->boundedSearch($search);
        $where = "role = 'admin'";
        $parameters = [];
        if ($search !== '') {
            $where .= ' AND (name LIKE :search ESCAPE \'\\\' '
                . 'OR email LIKE :search ESCAPE \'\\\' '
                . 'OR CAST(id AS TEXT) = :exact_id)';
            $parameters = [
                'search' => '%' . $this->escapeLike($search) . '%',
                'exact_id' => ctype_digit($search) ? $search : '',
            ];
        }

        $statement = $this->database->prepare(
            'SELECT id, name, email, photo, unique_id, account_status '
            . 'FROM users WHERE ' . $where . ' ORDER BY id DESC LIMIT 200'
        );
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $authenticatedAdmin
     * @param array<string, mixed> $input
     * @return array{errors: ErrorBag, values: array{name: string, username: string, email: string, phone: string, address: string}}
     */
    public function updateOrdinaryUser(array $authenticatedAdmin, int $userId, array $input): array
    {
        $validated = $this->validateAccountInput($input);
        if ($validated['errors']->any()) {
            return $validated;
        }
        $values = $validated['values'];

        $this->executor->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($userId, $values): void {
                $target = $this->requireOrdinaryTarget($userId, (int) $actor['id']);
                $duplicate = $this->database->prepare(
                    'SELECT id FROM users WHERE id <> :id '
                    . 'AND (LOWER(TRIM(username)) = :username '
                    . 'OR LOWER(TRIM(email)) = :email) LIMIT 1'
                );
                $duplicate->execute([
                    'id' => $userId,
                    'username' => $values['username'],
                    'email' => $values['email'],
                ]);
                $conflict = $duplicate->fetch(PDO::FETCH_ASSOC);
                if (is_array($conflict)) {
                    throw new AdminActionRejected('That username or email is already in use.');
                }

                $claimed = $this->database->prepare(
                    'SELECT user_id FROM account_identity_claims WHERE user_id <> :id AND '
                    . "((identity_type = 'username' AND normalized_value = :username) "
                    . "OR (identity_type = 'email' AND normalized_value = :email)) LIMIT 1"
                );
                $claimed->execute([
                    'id' => $userId,
                    'username' => $values['username'],
                    'email' => $values['email'],
                ]);
                if ($claimed->fetchColumn() !== false) {
                    throw new AdminActionRejected('That username or email is already in use.');
                }

                $deleteClaims = $this->database->prepare(
                    'DELETE FROM account_identity_claims WHERE user_id = :id'
                );
                $deleteClaims->execute(['id' => $userId]);
                $insertClaim = $this->database->prepare(
                    'INSERT INTO account_identity_claims '
                    . '(identity_type, normalized_value, user_id, claimed_at_utc) '
                    . 'VALUES (:identity_type, :normalized_value, :user_id, :claimed_at_utc)'
                );
                foreach (['username', 'email'] as $identityType) {
                    $insertClaim->execute([
                        'identity_type' => $identityType,
                        'normalized_value' => $values[$identityType],
                        'user_id' => $userId,
                        'claimed_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                    ]);
                    if ($insertClaim->rowCount() !== 1) {
                        throw new AdminActionRejected('The account identity could not be reserved.');
                    }
                }

                $statement = $this->database->prepare(
                    "UPDATE users SET name = :name, username = :username, email = :email, "
                    . "phone = :phone, address = :address, auth_version = auth_version + 1 "
                    . "WHERE id = :id AND role = 'user'"
                );
                $statement->execute([
                    'name' => $values['name'],
                    'username' => $values['username'],
                    'email' => $values['email'],
                    'phone' => $values['phone'],
                    'address' => $values['address'],
                    'id' => $userId,
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new AdminActionRejected('The account could not be updated.');
                }

                $audit->record(
                    (int) $actor['id'],
                    'admin.account.updated',
                    'user',
                    $userId,
                    [
                        'previous_status' => (string) $target['account_status'],
                        'fields' => 'name,username,email,phone,address',
                    ]
                );
            }
        );

        return $validated;
    }

    /** @param array<string, mixed> $authenticatedAdmin */
    public function setOrdinaryUserStatus(
        array $authenticatedAdmin,
        int $userId,
        string $desiredStatus
    ): void {
        if (!in_array($desiredStatus, ['active', 'disabled'], true)) {
            throw new AdminActionRejected('The requested account status is invalid.');
        }

        $this->executor->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($userId, $desiredStatus): void {
                $target = $this->requireOrdinaryTarget($userId, (int) $actor['id']);
                $currentStatus = (string) $target['account_status'];
                $requiredCurrentStatus = $desiredStatus === 'disabled' ? 'active' : 'disabled';
                if ($currentStatus !== $requiredCurrentStatus) {
                    throw new AdminActionRejected('The account is not in a state that permits this action.');
                }

                $statement = $this->database->prepare(
                    "UPDATE users SET account_status = :desired_status, "
                    . "auth_version = auth_version + 1 "
                    . "WHERE id = :id AND role = 'user' AND account_status = :current_status"
                );
                $statement->execute([
                    'desired_status' => $desiredStatus,
                    'id' => $userId,
                    'current_status' => $requiredCurrentStatus,
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new AdminActionRejected('The account status could not be changed.');
                }

                $audit->record(
                    (int) $actor['id'],
                    $desiredStatus === 'disabled'
                        ? 'admin.account.disabled'
                        : 'admin.account.enabled',
                    'user',
                    $userId,
                    ['previous_status' => $currentStatus, 'new_status' => $desiredStatus]
                );
            }
        );
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function messages(string $search, string $filter, int $page): array
    {
        $search = $this->boundedSearch($search);
        $filter = in_array($filter, ['all', 'replied', 'pending'], true) ? $filter : 'all';
        $page = max(1, $page);
        $where = [];
        $parameters = [];
        if ($filter === 'replied') {
            $where[] = 'replied = 1';
        } elseif ($filter === 'pending') {
            $where[] = 'replied = 0';
        }
        if ($search !== '') {
            $where[] = '(branch LIKE :search ESCAPE \'\\\' '
                . 'OR message LIKE :search ESCAPE \'\\\' '
                . 'OR user_name LIKE :search ESCAPE \'\\\' '
                . 'OR created_at LIKE :search ESCAPE \'\\\')';
            $parameters['search'] = '%' . $this->escapeLike($search) . '%';
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $count = $this->database->prepare('SELECT COUNT(*) FROM messages' . $whereSql);
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($page, $pages);

        $statement = $this->database->prepare(
            'SELECT id, user_id, user_name, branch, message, admin_id, replied_message, '
            . 'replied, read, created_at FROM messages' . $whereSql
            . ' ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $key => $value) {
            $statement->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', self::PAGE_SIZE, PDO::PARAM_INT);
        $statement->bindValue(':offset', ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        $statement->execute();

        return [
            'rows' => $statement->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /** @param array<string, mixed> $authenticatedAdmin */
    public function replyToMessage(array $authenticatedAdmin, int $messageId, mixed $reply): void
    {
        $reply = $this->validText($reply, self::MAX_REPLY_BYTES);
        if ($reply === '') {
            throw new AdminActionRejected('Enter a reply no longer than 2,000 characters.');
        }

        $this->executor->run(
            $authenticatedAdmin,
            function (array $actor, AuditLogger $audit) use ($messageId, $reply): void {
                if ($messageId < 1) {
                    throw new AdminActionRejected('The message is unavailable.');
                }
                $lookup = $this->database->prepare(
                    'SELECT id, replied FROM messages WHERE id = :id LIMIT 1'
                );
                $lookup->execute(['id' => $messageId]);
                $message = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!is_array($message) || (int) $message['replied'] !== 0) {
                    throw new AdminActionRejected('The message is unavailable for reply.');
                }

                $statement = $this->database->prepare(
                    'UPDATE messages SET replied_message = :reply, replied = 1, admin_id = :admin_id '
                    . 'WHERE id = :id AND replied = 0'
                );
                $statement->execute([
                    'reply' => $reply,
                    'admin_id' => (int) $actor['id'],
                    'id' => $messageId,
                ]);
                if ($statement->rowCount() !== 1) {
                    throw new AdminActionRejected('The message could not be replied to.');
                }

                $audit->record(
                    (int) $actor['id'],
                    'admin.message.replied',
                    'message',
                    $messageId
                );
            }
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array{errors: ErrorBag, values: array{name: string, username: string, email: string, phone: string, address: string}}
     */
    private function validateAccountInput(array $input): array
    {
        $errors = new ErrorBag();
        $name = $this->validText($input['name'] ?? null, self::MAX_NAME_BYTES);
        try {
            $username = IdentityNormalizer::username($input['username'] ?? null);
        } catch (AccountProvisioningRejected) {
            $username = '';
        }
        try {
            $email = IdentityNormalizer::email($input['email'] ?? null);
        } catch (AccountProvisioningRejected) {
            $email = '';
        }
        $phone = $this->validText($input['phone'] ?? '', self::MAX_PHONE_BYTES);
        $address = $this->validText($input['address'] ?? '', self::MAX_ADDRESS_BYTES);

        if ($name === '') {
            $errors->add('name', 'Enter a name no longer than 120 characters.');
        }
        if ($username === '') {
            $errors->add('username', 'Use 3–64 letters, numbers, dots, dashes, or underscores.');
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors->add('email', 'Enter a valid email address.');
        }
        if (($input['phone'] ?? '') !== '' && $phone === '') {
            $errors->add('phone', 'Enter a phone number no longer than 50 characters.');
        }
        if (($input['address'] ?? '') !== '' && $address === '') {
            $errors->add('address', 'Enter an address no longer than 500 characters.');
        }

        foreach (['role', 'account_status', 'password', 'unique_id', 'photo', 'rating'] as $forbidden) {
            if (array_key_exists($forbidden, $input)) {
                $errors->add('request', 'Only public account details can be updated here.');
                break;
            }
        }

        return [
            'errors' => $errors,
            'values' => compact('name', 'username', 'email', 'phone', 'address'),
        ];
    }

    /** @return array<string, mixed> */
    private function requireOrdinaryTarget(int $userId, int $actorUserId): array
    {
        if ($userId < 1 || $userId === $actorUserId) {
            throw new AdminActionRejected('The account is unavailable for this action.');
        }
        $statement = $this->database->prepare(
            'SELECT id, role, account_status FROM users WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $userId]);
        $target = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($target) || ($target['role'] ?? null) !== 'user') {
            throw new AdminActionRejected('The account is unavailable for this action.');
        }

        return $target;
    }

    private function validText(mixed $value, int $maximumBytes): string
    {
        if (!is_string($value)
            || str_contains($value, "\0")
            || preg_match('//u', $value) !== 1
        ) {
            return '';
        }
        $value = trim($value);

        return strlen($value) <= $maximumBytes ? $value : '';
    }

    private function boundedSearch(string $search): string
    {
        $search = trim($search);
        return strlen($search) <= 200 && !str_contains($search, "\0")
            && preg_match('//u', $search) === 1
            ? $search
            : '';
    }

    private function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }
}
