<?php

declare(strict_types=1);

namespace PageFlow\Account;

use PDO;
use RuntimeException;
use Throwable;

final class PasswordRecoveryService
{
    public const TOKEN_BYTES = 32;
    public const TOKEN_TTL_SECONDS = 900;
    public const MIN_PASSWORD_BYTES = 12;
    public const MAX_PASSWORD_BYTES = 72;

    private const REQUEST_IDENTITY_SCOPE = 'account_recovery.request.identity';
    private const REQUEST_CLIENT_SCOPE = 'account_recovery.request.client';
    private const CONSUME_TOKEN_SCOPE = 'account_recovery.consume.token';
    private const CONSUME_CLIENT_SCOPE = 'account_recovery.consume.client';
    private const MALFORMED_TOKEN_SUBJECT_SHA256 =
        '93019e5b1eb50cd81b8d2163d73fd4f5dac593744d11ef7967a1067dd1722c4f';
    private const MAXIMUM_PRUNE_ROWS = 1000;

    public function __construct(
        private readonly PDO $database,
        private readonly RecoveryThrottle $throttle,
        private readonly ?RecoveryTokenDelivery $delivery = null
    ) {
    }

    /**
     * Return exactly the same public value for missing, disabled, malformed,
     * throttled, delivery-failed, and eligible accounts. A raw token is passed
     * only to the explicitly injected delivery adapter and is never returned.
     */
    public function requestRecovery(
        mixed $emailInput,
        mixed $clientKeyInput,
        ?int $nowEpoch = null
    ): RecoveryRequestOutcome {
        $outcome = new RecoveryRequestOutcome();
        $now = $this->now($nowEpoch);
        $email = $this->normalizedEmail($emailInput);
        $clientKey = $this->boundedClientKey($clientKeyInput);

        // Generate the same cryptographic work before account lookup. The raw
        // value leaves this method only through the delivery boundary below.
        $rawToken = self::generateRawToken();
        $tokenHash = hash('sha256', $rawToken);
        $identitySubject = hash('sha256', $email ?? 'invalid-email');
        $clientSubject = hash('sha256', $clientKey);

        try {
            $identityAllowed = $this->throttle->consume(
                self::REQUEST_IDENTITY_SCOPE,
                $identitySubject,
                $now
            );
            $clientAllowed = $this->throttle->consume(
                self::REQUEST_CLIENT_SCOPE,
                $clientSubject,
                $now
            );
        } catch (Throwable) {
            return $outcome;
        }

        if (!$identityAllowed || !$clientAllowed || $email === null || $this->delivery === null) {
            return $outcome;
        }

        $issuedAt = self::utc($now);
        $expiresAt = self::utc($now + self::TOKEN_TTL_SECONDS);
        $issuedAccountId = null;
        $issuedTokenId = null;
        try {
            $account = $this->eligibleAccountByEmail($email);
            if ($account === null) {
                return $outcome;
            }
            $accountId = (int) $account['id'];
            $issuedToken = $this->issueInactiveToken(
                $accountId,
                $email,
                $tokenHash,
                $issuedAt,
                $expiresAt
            );
            if ($issuedToken === null) {
                return $outcome;
            }
            $issuedAccountId = $accountId;
            $issuedTokenId = $issuedToken['id'];

            $delivered = false;
            try {
                $delivered = $this->delivery->deliver(
                    $accountId,
                    $issuedToken['destination'],
                    $rawToken,
                    $expiresAt
                );
            } catch (Throwable) {
                $delivered = false;
            }

            if ($delivered) {
                try {
                    $this->activateToken($accountId, $issuedTokenId, $tokenHash, $now);
                } catch (Throwable) {
                    // Delivery succeeded but activation did not. The inactive
                    // token remains unusable and the public response stays generic.
                    $this->bestEffortInvalidate($accountId, $issuedTokenId, $tokenHash, $now);
                }
            } else {
                $this->bestEffortInvalidate($accountId, $issuedTokenId, $tokenHash, $now);
            }
        } catch (Throwable) {
            if ($issuedAccountId !== null && $issuedTokenId !== null) {
                $this->bestEffortInvalidate(
                    $issuedAccountId,
                    $issuedTokenId,
                    $tokenHash,
                    $now
                );
            }
        }

        return $outcome;
    }

    /**
     * Atomically consume one active token and invalidate every authenticated
     * session by increasing users.auth_version with the password update.
     */
    public function resetPassword(
        #[\SensitiveParameter] mixed $rawTokenInput,
        #[\SensitiveParameter] mixed $newPassword,
        #[\SensitiveParameter] mixed $passwordConfirmation,
        mixed $clientKeyInput,
        ?int $nowEpoch = null
    ): bool {
        $now = $this->now($nowEpoch);
        $tokenHash = $this->tokenHash($rawTokenInput);
        $tokenSubject = $tokenHash ?? self::MALFORMED_TOKEN_SUBJECT_SHA256;
        $clientSubject = hash('sha256', $this->boundedClientKey($clientKeyInput));
        try {
            $tokenAllowed = $this->throttle->consume(
                self::CONSUME_TOKEN_SCOPE,
                $tokenSubject,
                $now
            );
            $clientAllowed = $this->throttle->consume(
                self::CONSUME_CLIENT_SCOPE,
                $clientSubject,
                $now
            );
        } catch (Throwable) {
            return false;
        }
        if (!$tokenAllowed || !$clientAllowed || $tokenHash === null) {
            return false;
        }

        $replacementHash = $this->replacementPasswordHash($newPassword, $passwordConfirmation);
        $nowUtc = self::utc($now);
        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;

            $lookup = $this->database->prepare(
                'SELECT recovery.id, recovery.account_id, users.auth_version '
                . 'FROM account_recovery_tokens recovery '
                . 'INNER JOIN users ON users.id = recovery.account_id '
                . 'WHERE recovery.token_hash_sha256 = :token_hash_sha256 '
                . 'AND recovery.activated_at_utc IS NOT NULL '
                . 'AND recovery.used_at_utc IS NULL '
                . 'AND recovery.invalidated_at_utc IS NULL '
                . 'AND recovery.expires_at_utc > :now_utc '
                . "AND users.account_status = 'active' LIMIT 1"
            );
            $lookup->execute([
                'token_hash_sha256' => $tokenHash,
                'now_utc' => $nowUtc,
            ]);
            $record = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!is_array($record)) {
                $this->database->exec('ROLLBACK');
                $transactionStarted = false;
                return false;
            }

            $tokenId = (int) $record['id'];
            $accountId = (int) $record['account_id'];
            $authVersion = (int) $record['auth_version'];
            if ($tokenId < 1 || $accountId < 1 || $authVersion < 1) {
                throw new RuntimeException('The recovery record is invalid.');
            }

            $consume = $this->database->prepare(
                'UPDATE account_recovery_tokens SET used_at_utc = :used_at_utc '
                . 'WHERE id = :id AND account_id = :account_id '
                . 'AND token_hash_sha256 = :token_hash_sha256 '
                . 'AND activated_at_utc IS NOT NULL AND used_at_utc IS NULL '
                . 'AND invalidated_at_utc IS NULL AND expires_at_utc > :now_utc'
            );
            $consume->execute([
                'used_at_utc' => $nowUtc,
                'id' => $tokenId,
                'account_id' => $accountId,
                'token_hash_sha256' => $tokenHash,
                'now_utc' => $nowUtc,
            ]);
            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('The recovery token was not consumed.');
            }

            $updateAccount = $this->database->prepare(
                'UPDATE users SET password = :password_hash, auth_version = auth_version + 1 '
                . "WHERE id = :id AND account_status = 'active' AND auth_version = :auth_version"
            );
            $updateAccount->execute([
                'password_hash' => $replacementHash,
                'id' => $accountId,
                'auth_version' => $authVersion,
            ]);
            if ($updateAccount->rowCount() !== 1) {
                throw new RuntimeException('The account credential was not updated.');
            }

            $invalidateOthers = $this->database->prepare(
                'UPDATE account_recovery_tokens SET invalidated_at_utc = :invalidated_at_utc '
                . 'WHERE account_id = :account_id AND id <> :used_id '
                . 'AND used_at_utc IS NULL AND invalidated_at_utc IS NULL'
            );
            $invalidateOthers->execute([
                'invalidated_at_utc' => $nowUtc,
                'account_id' => $accountId,
                'used_id' => $tokenId,
            ]);

            $this->database->exec('COMMIT');
            $transactionStarted = false;
            return true;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }
    }

    /**
     * Delete a bounded batch of consumed or expired recovery records. Invalid
     * but unexpired records remain until their expiry, and legacy users reset
     * columns are deliberately outside this operation.
     */
    public function pruneExpiredOrConsumedTokens(
        ?int $nowEpoch = null,
        int $maximumRows = 250
    ): int {
        if ($maximumRows < 1 || $maximumRows > self::MAXIMUM_PRUNE_ROWS) {
            throw new RuntimeException('Select a valid recovery-token prune batch size.');
        }

        $nowUtc = self::utc($this->now($nowEpoch));
        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
            $delete = $this->database->prepare(
                'DELETE FROM account_recovery_tokens WHERE id IN ('
                . 'SELECT id FROM account_recovery_tokens '
                . 'WHERE used_at_utc IS NOT NULL OR expires_at_utc <= :now_utc '
                . 'ORDER BY (used_at_utc IS NULL) ASC, id ASC LIMIT :maximum_rows)'
            );
            $delete->bindValue('now_utc', $nowUtc, PDO::PARAM_STR);
            $delete->bindValue('maximum_rows', $maximumRows, PDO::PARAM_INT);
            $delete->execute();
            $deleted = $delete->rowCount();
            if ($deleted < 0 || $deleted > $maximumRows) {
                throw new RuntimeException('Recovery-token pruning exceeded its bounded batch.');
            }
            $this->database->exec('COMMIT');
            $transactionStarted = false;
            return $deleted;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }
    }

    /**
     * Issue and reveal a token only to the local CLI in an explicit development
     * process. There is intentionally no retrieval API because SQLite stores
     * only the irreversible SHA-256 digest.
     */
    public function issueForDevelopment(int $accountId, ?int $nowEpoch = null): DevelopmentRecoveryToken
    {
        $environment = strtolower(trim((string) (getenv('PAGEFLOW_ENV') ?: 'production')));
        if ($environment !== 'development') {
            throw new RuntimeException('Raw recovery tokens are unavailable outside development.');
        }
        if ($accountId < 1) {
            throw new RuntimeException('Select a valid development account.');
        }

        $now = $this->now($nowEpoch);
        $issuedAt = self::utc($now);
        $expiresAt = self::utc($now + self::TOKEN_TTL_SECONDS);
        $rawToken = self::generateRawToken();
        $tokenHash = hash('sha256', $rawToken);
        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
            $account = $this->database->prepare(
                "SELECT id FROM users WHERE id = :id AND account_status = 'active' LIMIT 1"
            );
            $account->execute(['id' => $accountId]);
            if ($account->fetchColumn() === false) {
                throw new RuntimeException('The development account is unavailable.');
            }

            $invalidate = $this->database->prepare(
                'UPDATE account_recovery_tokens SET invalidated_at_utc = :invalidated_at_utc '
                . 'WHERE account_id = :account_id '
                . 'AND used_at_utc IS NULL AND invalidated_at_utc IS NULL'
            );
            $invalidate->execute([
                'invalidated_at_utc' => $issuedAt,
                'account_id' => $accountId,
            ]);

            $insert = $this->database->prepare(
                'INSERT INTO account_recovery_tokens '
                . '(account_id, token_hash_sha256, issued_at_utc, expires_at_utc, activated_at_utc) '
                . 'VALUES (:account_id, :token_hash_sha256, :issued_at_utc, '
                . ':expires_at_utc, :activated_at_utc)'
            );
            $insert->execute([
                'account_id' => $accountId,
                'token_hash_sha256' => $tokenHash,
                'issued_at_utc' => $issuedAt,
                'expires_at_utc' => $expiresAt,
                'activated_at_utc' => $issuedAt,
            ]);
            if ($insert->rowCount() !== 1) {
                throw new RuntimeException('The development recovery token was not issued.');
            }

            $this->database->exec('COMMIT');
            $transactionStarted = false;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }

        return new DevelopmentRecoveryToken($accountId, $rawToken, $expiresAt);
    }

    private static function generateRawToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }

    private function tokenHash(mixed $rawToken): ?string
    {
        if (!is_string($rawToken)
            || strlen($rawToken) !== 43
            || preg_match('/^[A-Za-z0-9_-]{43}$/D', $rawToken) !== 1
        ) {
            return null;
        }

        return hash('sha256', $rawToken);
    }

    private function replacementPasswordHash(mixed $password, mixed $confirmation): string
    {
        $errors = [];
        if (!is_string($password)
            || strlen($password) < self::MIN_PASSWORD_BYTES
            || strlen($password) > self::MAX_PASSWORD_BYTES
            || str_contains($password, "\0")
        ) {
            $errors['password'] = 'Use a password between 12 and 72 bytes.';
        }
        if (!is_string($confirmation) || !is_string($password)
            || !hash_equals($password, $confirmation)
        ) {
            $errors['password_confirmation'] = 'The password confirmation does not match.';
        }
        if ($errors !== []) {
            throw new RecoveryPasswordRejected($errors);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            throw new RuntimeException('The replacement credential could not be secured.');
        }

        return $hash;
    }

    /** @return array{id: int, email: string}|null */
    private function eligibleAccountByEmail(string $normalizedEmail): ?array
    {
        $statement = $this->database->prepare(
            "SELECT id, email FROM users WHERE LOWER(TRIM(email)) = :email "
            . "AND account_status = 'active' ORDER BY id ASC LIMIT 2"
        );
        $statement->execute(['email' => $normalizedEmail]);
        $accounts = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($accounts) !== 1) {
            return null;
        }

        $accountId = (int) ($accounts[0]['id'] ?? 0);
        $destination = $this->deliveryDestination($accounts[0]['email'] ?? null);
        if ($accountId < 1
            || $destination === null
            || strtolower($destination) !== $normalizedEmail
        ) {
            return null;
        }

        return [
            'id' => $accountId,
            'email' => $destination,
        ];
    }

    /** @return array{id: int, destination: string}|null */
    private function issueInactiveToken(
        int $accountId,
        string $normalizedEmail,
        string $tokenHash,
        string $issuedAt,
        string $expiresAt
    ): ?array {
        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
            $account = $this->database->prepare(
                "SELECT email FROM users WHERE id = :id AND LOWER(TRIM(email)) = :email "
                . "AND account_status = 'active' LIMIT 1"
            );
            $account->execute(['id' => $accountId, 'email' => $normalizedEmail]);
            $destination = $this->deliveryDestination($account->fetchColumn());
            if ($destination === null || strtolower($destination) !== $normalizedEmail) {
                $this->database->exec('ROLLBACK');
                $transactionStarted = false;
                return null;
            }

            $insert = $this->database->prepare(
                'INSERT INTO account_recovery_tokens '
                . '(account_id, token_hash_sha256, issued_at_utc, expires_at_utc) '
                . 'VALUES (:account_id, :token_hash_sha256, :issued_at_utc, :expires_at_utc)'
            );
            $insert->execute([
                'account_id' => $accountId,
                'token_hash_sha256' => $tokenHash,
                'issued_at_utc' => $issuedAt,
                'expires_at_utc' => $expiresAt,
            ]);
            if ($insert->rowCount() !== 1) {
                throw new RuntimeException('The recovery token was not issued.');
            }
            $tokenId = (int) $this->database->lastInsertId();
            if ($tokenId < 1) {
                throw new RuntimeException('The recovery token sequence is unavailable.');
            }
            $this->database->exec('COMMIT');
            $transactionStarted = false;
            return ['id' => $tokenId, 'destination' => $destination];
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }
    }

    private function activateToken(
        int $accountId,
        int $tokenId,
        string $tokenHash,
        int $nowEpoch
    ): void {
        $nowUtc = self::utc($nowEpoch);
        $transactionStarted = false;
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $transactionStarted = true;
            $token = $this->database->prepare(
                'SELECT recovery.id FROM account_recovery_tokens recovery '
                . 'INNER JOIN users ON users.id = recovery.account_id '
                . 'WHERE recovery.id = :id AND recovery.account_id = :account_id '
                . 'AND recovery.token_hash_sha256 = :token_hash_sha256 '
                . 'AND recovery.activated_at_utc IS NULL '
                . 'AND recovery.used_at_utc IS NULL '
                . 'AND recovery.invalidated_at_utc IS NULL '
                . 'AND recovery.expires_at_utc > :now_utc '
                . 'AND NOT EXISTS ('
                . 'SELECT 1 FROM account_recovery_tokens newer '
                . 'WHERE newer.account_id = recovery.account_id AND newer.id > recovery.id) '
                . "AND users.account_status = 'active' LIMIT 1"
            );
            $token->execute([
                'id' => $tokenId,
                'account_id' => $accountId,
                'token_hash_sha256' => $tokenHash,
                'now_utc' => $nowUtc,
            ]);
            $selectedTokenId = $token->fetchColumn();
            if ($selectedTokenId === false || (int) $selectedTokenId !== $tokenId) {
                throw new RuntimeException('The delivered recovery token cannot be activated.');
            }

            $invalidate = $this->database->prepare(
                'UPDATE account_recovery_tokens SET invalidated_at_utc = :invalidated_at_utc '
                . 'WHERE account_id = :account_id AND id < :id '
                . 'AND used_at_utc IS NULL AND invalidated_at_utc IS NULL'
            );
            $invalidate->execute([
                'invalidated_at_utc' => $nowUtc,
                'account_id' => $accountId,
                'id' => (int) $tokenId,
            ]);

            $activate = $this->database->prepare(
                'UPDATE account_recovery_tokens SET activated_at_utc = :activated_at_utc '
                . 'WHERE id = :id AND account_id = :account_id '
                . 'AND token_hash_sha256 = :token_hash_sha256 '
                . 'AND activated_at_utc IS NULL AND used_at_utc IS NULL '
                . 'AND invalidated_at_utc IS NULL AND expires_at_utc > :now_utc '
                . 'AND NOT EXISTS ('
                . 'SELECT 1 FROM account_recovery_tokens newer '
                . 'WHERE newer.account_id = account_recovery_tokens.account_id '
                . 'AND newer.id > account_recovery_tokens.id)'
            );
            $activate->execute([
                'activated_at_utc' => $nowUtc,
                'id' => (int) $tokenId,
                'account_id' => $accountId,
                'token_hash_sha256' => $tokenHash,
                'now_utc' => $nowUtc,
            ]);
            if ($activate->rowCount() !== 1) {
                throw new RuntimeException('The recovery token was not activated.');
            }
            $this->database->exec('COMMIT');
            $transactionStarted = false;
        } catch (Throwable $exception) {
            if ($transactionStarted) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }
    }

    private function bestEffortInvalidate(
        int $accountId,
        int $tokenId,
        string $tokenHash,
        int $nowEpoch
    ): void {
        try {
            $statement = $this->database->prepare(
                'UPDATE account_recovery_tokens SET invalidated_at_utc = :invalidated_at_utc '
                . 'WHERE id = :id AND account_id = :account_id '
                . 'AND token_hash_sha256 = :token_hash_sha256 '
                . 'AND used_at_utc IS NULL AND invalidated_at_utc IS NULL'
            );
            $statement->execute([
                'invalidated_at_utc' => self::utc($nowEpoch),
                'id' => $tokenId,
                'account_id' => $accountId,
                'token_hash_sha256' => $tokenHash,
            ]);
        } catch (Throwable) {
            // The token is inserted inactive, so an invalidation failure cannot
            // make an undelivered or unactivated token consumable.
        }
    }

    private function normalizedEmail(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 254 || str_contains($value, "\0")) {
            return null;
        }
        $normalized = strtolower(trim($value));
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $normalized;
    }

    private function deliveryDestination(mixed $value): ?string
    {
        if (!is_string($value) || str_contains($value, "\0")) {
            return null;
        }
        $destination = trim($value);
        if ($destination === ''
            || strlen($destination) > 254
            || filter_var($destination, FILTER_VALIDATE_EMAIL) === false
        ) {
            return null;
        }

        return $destination;
    }

    private function boundedClientKey(mixed $value): string
    {
        if (!is_string($value)
            || $value === ''
            || strlen($value) > 512
            || str_contains($value, "\0")
        ) {
            return 'invalid-client';
        }

        return $value;
    }

    private function now(?int $nowEpoch): int
    {
        $now = $nowEpoch ?? time();
        if ($now < 1 || $now > PHP_INT_MAX - self::TOKEN_TTL_SECONDS) {
            throw new RuntimeException('The recovery clock is invalid.');
        }

        return $now;
    }

    private static function utc(int $epoch): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $epoch);
    }
}
