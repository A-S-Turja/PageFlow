<?php

declare(strict_types=1);

namespace PageFlow\Account;

use PageFlow\Admin\AdminMutationExecutor;
use PageFlow\Audit\AuditLogger;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class AccountProvisioningService
{
    private const INVITATION_MIN_TTL_SECONDS = 300;
    private const INVITATION_MAX_TTL_SECONDS = 86400;
    private const INVITATION_TOKEN_BYTES = 32;

    public function __construct(private readonly PDO $database)
    {
        $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->database->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->database->exec('PRAGMA foreign_keys = ON');
        if ((int) $this->database->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new RuntimeException('SQLite foreign-key enforcement is required.');
        }
    }

    /**
     * Public registration is structurally user-only. Client-supplied role,
     * status, invitation, and gate fields are never read by this method.
     *
     * @param array<string, mixed> $input
     */
    public function registerPublicUser(#[\SensitiveParameter] array $input): int
    {
        $account = $this->validateAccount($input);

        return $this->withImmediateTransaction(function () use ($account): int {
            $this->assertIdentityAvailable($account['username'], $account['email']);
            $userId = $this->insertAccount('user', 'NNU', $account);
            $this->claimIdentity($userId, $account['username'], $account['email']);

            return $userId;
        });
    }

    /** @param array<string, mixed> $input */
    public function bootstrapAdministrator(#[\SensitiveParameter] array $input): int
    {
        $this->assertLocalCli();
        $account = $this->validateAccount($input);

        return $this->withImmediateTransaction(function () use ($account): int {
            $administratorCount = (int) $this->database->query(
                "SELECT COUNT(*) FROM users WHERE LOWER(TRIM(COALESCE(role, ''))) = 'admin'"
            )->fetchColumn();
            if ($administratorCount !== 0) {
                throw new AccountProvisioningRejected(
                    'Local bootstrap is available only when no administrator record exists.'
                );
            }

            $this->assertIdentityAvailable($account['username'], $account['email']);
            $auditState = $this->captureAuditState();
            $userId = $this->insertAccount('admin', 'NNA', $account);
            $this->claimIdentity($userId, $account['username'], $account['email']);

            $audit = new AuditLogger($this->database);
            $audit->record(
                $userId,
                'admin.bootstrap.created',
                'user',
                $userId,
                ['channel' => 'local_cli']
            );
            $this->assertSingleAuditEvent($auditState, $audit, $userId);

            return $userId;
        });
    }

    /**
     * @return array{id: int, token: string, expires_at_utc: string}
     */
    public function issueAdministratorInvitation(
        int $actorUserId,
        #[\SensitiveParameter] mixed $currentPassword,
        int $ttlSeconds = 3600
    ): array {
        $this->assertLocalCli();
        if ($actorUserId < 1
            || !is_string($currentPassword)
            || $currentPassword === ''
            || strlen($currentPassword) > 4096
            || str_contains($currentPassword, "\0")
        ) {
            throw new AccountProvisioningRejected('Administrator authentication failed.');
        }
        if ($ttlSeconds < self::INVITATION_MIN_TTL_SECONDS
            || $ttlSeconds > self::INVITATION_MAX_TTL_SECONDS
        ) {
            throw new AccountProvisioningRejected(
                'Invitation lifetime must be between 300 and 86,400 seconds.'
            );
        }

        $executor = new AdminMutationExecutor($this->database);

        return $executor->run(
            ['id' => $actorUserId],
            function (array $actor, AuditLogger $audit) use ($currentPassword, $ttlSeconds): array {
                $passwordStatement = $this->database->prepare(
                    'SELECT password FROM users WHERE id = :id LIMIT 1'
                );
                $passwordStatement->execute(['id' => (int) $actor['id']]);
                $storedHash = $passwordStatement->fetchColumn();
                if (!is_string($storedHash) || !password_verify($currentPassword, $storedHash)) {
                    throw new AccountProvisioningRejected('Administrator authentication failed.');
                }

                $issuedAt = $this->utcNow();
                $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttlSeconds);
                $token = $this->newInvitationToken();
                $tokenHash = hash('sha256', $token);
                $insert = $this->database->prepare(
                    'INSERT INTO admin_invitations '
                    . '(token_hash_sha256, issued_by_user_id, issued_at_utc, expires_at_utc) '
                    . 'VALUES (:token_hash, :issuer_id, :issued_at, :expires_at)'
                );
                $insert->execute([
                    'token_hash' => $tokenHash,
                    'issuer_id' => (int) $actor['id'],
                    'issued_at' => $issuedAt,
                    'expires_at' => $expiresAt,
                ]);
                if ($insert->rowCount() !== 1) {
                    throw new RuntimeException('The administrator invitation was not recorded.');
                }
                $invitationId = $this->lastInsertId('administrator invitation');

                $audit->record(
                    (int) $actor['id'],
                    'admin.invitation.issued',
                    'admin_invitation',
                    $invitationId,
                    ['expires_at_utc' => $expiresAt, 'channel' => 'local_cli']
                );

                return [
                    'id' => $invitationId,
                    'token' => $token,
                    'expires_at_utc' => $expiresAt,
                ];
            }
        );
    }

    /** @param array<string, mixed> $input */
    public function consumeAdministratorInvitation(
        #[\SensitiveParameter] mixed $token,
        #[\SensitiveParameter] array $input
    ): int {
        $this->assertLocalCli();
        if (!is_string($token)
            || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1
        ) {
            throw new AccountProvisioningRejected(
                'The administrator invitation is invalid, expired, or already used.'
            );
        }
        $tokenHash = hash('sha256', $token);
        $account = $this->validateAccount($input);

        return $this->withImmediateTransaction(function () use ($tokenHash, $account): int {
            $now = $this->utcNow();
            $lookup = $this->database->prepare(
                'SELECT admin_invitations.id, admin_invitations.issued_by_user_id, '
                . 'admin_invitations.expires_at_utc, admin_invitations.consumed_at_utc, '
                . 'users.role AS issuer_role, users.account_status AS issuer_status '
                . 'FROM admin_invitations '
                . 'JOIN users ON users.id = admin_invitations.issued_by_user_id '
                . 'WHERE admin_invitations.token_hash_sha256 = :token_hash LIMIT 1'
            );
            $lookup->execute(['token_hash' => $tokenHash]);
            $invitation = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!is_array($invitation)
                || $invitation['consumed_at_utc'] !== null
                || !is_string($invitation['expires_at_utc'])
                || $invitation['expires_at_utc'] <= $now
                || $invitation['issuer_role'] !== 'admin'
                || $invitation['issuer_status'] !== 'active'
            ) {
                throw new AccountProvisioningRejected(
                    'The administrator invitation is invalid, expired, or already used.'
                );
            }

            $issuerId = (int) $invitation['issued_by_user_id'];
            $invitationId = (int) $invitation['id'];
            $this->assertIdentityAvailable($account['username'], $account['email']);
            $auditState = $this->captureAuditState();
            $userId = $this->insertAccount('admin', 'NNA', $account);
            $this->claimIdentity($userId, $account['username'], $account['email']);

            $consume = $this->database->prepare(
                'UPDATE admin_invitations '
                . 'SET consumed_at_utc = :consumed_at, consumed_by_user_id = :consumer_id '
                . 'WHERE id = :id AND token_hash_sha256 = :token_hash '
                . 'AND consumed_at_utc IS NULL AND consumed_by_user_id IS NULL '
                . 'AND expires_at_utc > :consumed_at'
            );
            $consume->execute([
                'consumed_at' => $now,
                'consumer_id' => $userId,
                'id' => $invitationId,
                'token_hash' => $tokenHash,
            ]);
            if ($consume->rowCount() !== 1) {
                throw new AccountProvisioningRejected(
                    'The administrator invitation is invalid, expired, or already used.'
                );
            }

            $audit = new AuditLogger($this->database);
            $audit->record(
                $issuerId,
                'admin.invitation.consumed',
                'user',
                $userId,
                ['invitation_id' => $invitationId, 'channel' => 'local_cli']
            );
            $this->assertSingleAuditEvent($auditState, $audit, $issuerId);

            return $userId;
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, username: string, email: string, phone: string, address: string, password_hash: string}
     */
    private function validateAccount(#[\SensitiveParameter] array $input): array
    {
        $name = IdentityNormalizer::requiredText(
            $input['name'] ?? null,
            IdentityNormalizer::MAX_NAME_BYTES,
            'Enter a valid name no longer than 120 bytes.'
        );
        $username = IdentityNormalizer::username($input['username'] ?? null);
        $email = IdentityNormalizer::email($input['email'] ?? null);
        $phone = IdentityNormalizer::optionalText(
            $input['phone'] ?? null,
            IdentityNormalizer::MAX_PHONE_BYTES,
            'Enter a valid phone number no longer than 50 bytes.'
        );
        $address = IdentityNormalizer::optionalText(
            $input['address'] ?? null,
            IdentityNormalizer::MAX_ADDRESS_BYTES,
            'Enter a valid address no longer than 500 bytes.'
        );
        $password = IdentityNormalizer::password(
            $input['password'] ?? null,
            $input['confirm'] ?? null
        );
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash)) {
            throw new RuntimeException('Password hashing failed.');
        }

        return [
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'phone' => $phone,
            'address' => $address,
            'password_hash' => $passwordHash,
        ];
    }

    private function assertIdentityAvailable(string $username, string $email): void
    {
        $legacy = $this->database->prepare(
            'SELECT id FROM users '
            . 'WHERE LOWER(TRIM(username)) = :username '
            . 'OR LOWER(TRIM(email)) = :email LIMIT 1'
        );
        $legacy->execute(['username' => $username, 'email' => $email]);
        if ($legacy->fetchColumn() !== false) {
            throw new AccountProvisioningRejected('The username or email address is unavailable.');
        }

        $claim = $this->database->prepare(
            'SELECT user_id FROM account_identity_claims '
            . "WHERE (identity_type = 'username' AND normalized_value = :username) "
            . "OR (identity_type = 'email' AND normalized_value = :email) LIMIT 1"
        );
        $claim->execute(['username' => $username, 'email' => $email]);
        if ($claim->fetchColumn() !== false) {
            throw new AccountProvisioningRejected('The username or email address is unavailable.');
        }
    }

    /**
     * @param array{name: string, username: string, email: string, phone: string, address: string, password_hash: string} $account
     */
    private function insertAccount(string $role, string $identifierPrefix, array $account): int
    {
        if (!in_array($role, ['user', 'admin'], true)
            || !in_array($identifierPrefix, ['NNU', 'NNA'], true)
        ) {
            throw new RuntimeException('The account provisioning role is invalid.');
        }

        $uniqueId = $this->nextUniqueId($identifierPrefix);
        $statement = $this->database->prepare(
            'INSERT INTO users '
            . '(name, username, photo, email, phone, address, password, role, unique_id, '
            . 'account_status, auth_version) '
            . 'VALUES (:name, :username, :photo, :email, :phone, :address, :password, :role, '
            . ':unique_id, :account_status, :auth_version)'
        );
        try {
            $statement->execute([
                'name' => $account['name'],
                'username' => $account['username'],
                'photo' => 'assets/profiles/1.jpg',
                'email' => $account['email'],
                'phone' => $account['phone'],
                'address' => $account['address'],
                'password' => $account['password_hash'],
                'role' => $role,
                'unique_id' => $uniqueId,
                'account_status' => 'active',
                'auth_version' => 1,
            ]);
        } catch (PDOException $exception) {
            if ($this->isConstraintViolation($exception)) {
                throw new AccountProvisioningRejected(
                    'The username or email address is unavailable.',
                    0,
                    $exception
                );
            }
            throw $exception;
        }
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('The account was not created.');
        }

        return $this->lastInsertId('account');
    }

    private function claimIdentity(int $userId, string $username, string $email): void
    {
        $statement = $this->database->prepare(
            'INSERT INTO account_identity_claims '
            . '(identity_type, normalized_value, user_id, claimed_at_utc) '
            . 'VALUES (:identity_type, :normalized_value, :user_id, :claimed_at_utc)'
        );
        foreach (['username' => $username, 'email' => $email] as $type => $value) {
            try {
                $statement->execute([
                    'identity_type' => $type,
                    'normalized_value' => $value,
                    'user_id' => $userId,
                    'claimed_at_utc' => $this->utcNow(),
                ]);
            } catch (PDOException $exception) {
                if ($this->isConstraintViolation($exception)) {
                    throw new AccountProvisioningRejected(
                        'The username or email address is unavailable.',
                        0,
                        $exception
                    );
                }
                throw $exception;
            }
            if ($statement->rowCount() !== 1) {
                throw new RuntimeException('The normalized account identity was not claimed.');
            }
        }
    }

    private function nextUniqueId(string $prefix): string
    {
        $statement = $this->database->prepare(
            'SELECT unique_id FROM users WHERE unique_id LIKE :prefix ORDER BY id ASC'
        );
        $statement->execute(['prefix' => $prefix . '%']);
        $maximum = 0;
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $identifier) {
            if (is_string($identifier)
                && preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/D', $identifier, $matches) === 1
            ) {
                $maximum = max($maximum, (int) $matches[1]);
            }
        }
        if ($maximum >= 999999999) {
            throw new AccountProvisioningRejected('The account identifier sequence is exhausted.');
        }

        return $prefix . str_pad((string) ($maximum + 1), 6, '0', STR_PAD_LEFT);
    }

    /** @return array{rows: int, maximum_id: int} */
    private function captureAuditState(): array
    {
        return [
            'rows' => (int) $this->database->query(
                'SELECT COUNT(*) FROM audit_events'
            )->fetchColumn(),
            'maximum_id' => (int) $this->database->query(
                'SELECT COALESCE(MAX(id), 0) FROM audit_events'
            )->fetchColumn(),
        ];
    }

    /** @param array{rows: int, maximum_id: int} $before */
    private function assertSingleAuditEvent(array $before, AuditLogger $audit, int $actorUserId): void
    {
        $eventIds = $audit->recordedEventIds();
        if ($audit->recordCount() !== 1
            || count($eventIds) !== 1
            || (int) $this->database->query('SELECT COUNT(*) FROM audit_events')->fetchColumn()
                !== $before['rows'] + 1
        ) {
            throw new RuntimeException('Provisioning must create exactly one audit event.');
        }

        $statement = $this->database->prepare(
            'SELECT actor_user_id FROM audit_events WHERE id = :id AND id > :minimum_id'
        );
        $statement->execute(['id' => $eventIds[0], 'minimum_id' => $before['maximum_id']]);
        if ((int) $statement->fetchColumn() !== $actorUserId) {
            throw new RuntimeException('The provisioning audit actor is invalid.');
        }
    }

    private function newInvitationToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::INVITATION_TOKEN_BYTES)), '+/', '-_'), '=');
    }

    private function utcNow(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    private function lastInsertId(string $resource): int
    {
        $identifier = filter_var(
            $this->database->lastInsertId(),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (!is_int($identifier)) {
            throw new RuntimeException('The ' . $resource . ' identifier is invalid.');
        }

        return $identifier;
    }

    private function isConstraintViolation(PDOException $exception): bool
    {
        return $exception->getCode() === '23000'
            || (int) ($exception->errorInfo[1] ?? 0) === 19;
    }

    private function assertLocalCli(): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new AccountProvisioningRejected(
                'Administrator provisioning is available only from the local CLI.'
            );
        }
    }

    /** @template T @param callable(): T $operation @return T */
    private function withImmediateTransaction(callable $operation): mixed
    {
        if ($this->database->inTransaction()) {
            throw new RuntimeException('Account provisioning cannot join another transaction.');
        }

        $started = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $started = true;
            $result = $operation();
            $this->database->exec('COMMIT');
            $started = false;

            return $result;
        } catch (Throwable $exception) {
            if ($started) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }
    }
}
