<?php

declare(strict_types=1);

namespace PageFlow\Security;

use PageFlow\Http\SessionManager;
use PDO;
use PDOException;
use RuntimeException;

final class AuthenticationRequired extends RuntimeException
{
}

final class Auth
{
    private const SESSION_KEY = '_pageflow_authenticated_user';
    // Match the current bcrypt work factor so an absent identity does not take
    // a materially cheaper verification path than an existing account.
    private const DUMMY_PASSWORD_HASH = '$2y$12$WDXmo/mHZt5zhJW2P1P9suJVSVikBdllVrkYVr.yOKptSdMxxxh.e';

    public function __construct(private readonly PDO $database)
    {
    }

    public function attempt(mixed $identity, mixed $password): bool
    {
        SessionManager::start();
        if (!is_string($identity) || !is_string($password)) {
            password_verify('', self::DUMMY_PASSWORD_HASH);
            return false;
        }

        $identity = trim($identity);
        if ($identity === ''
            || strlen($identity) > 254
            || $password === ''
            || strlen($password) > 4096
            || str_contains($password, "\0")
        ) {
            password_verify('', self::DUMMY_PASSWORD_HASH);
            return false;
        }

        try {
            $statement = $this->database->prepare(
                'SELECT id, name, username, email, phone, address, photo, password, role, '
                . 'unique_id, account_status, auth_version '
                . 'FROM users WHERE LOWER(TRIM(username)) = :identity '
                . 'OR LOWER(TRIM(email)) = :identity ORDER BY id ASC LIMIT 2'
            );
            $statement->execute(['identity' => strtolower($identity)]);
            $matches = $statement->fetchAll(PDO::FETCH_ASSOC);
            $user = count($matches) === 1 ? $matches[0] : null;
        } catch (PDOException $exception) {
            throw new RuntimeException('Account security metadata is unavailable.', 0, $exception);
        }

        $hash = is_array($user) && is_string($user['password'] ?? null)
            ? $user['password']
            : self::DUMMY_PASSWORD_HASH;
        $passwordMatches = password_verify($password, $hash);
        if (!is_array($user)
            || !$passwordMatches
            || !AuthorizationPolicy::isActive($user)
            || !in_array($user['role'] ?? null, [
                AuthorizationPolicy::USER_ROLE,
                AuthorizationPolicy::ADMIN_ROLE,
            ], true)
        ) {
            return false;
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $replacement = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($replacement)) {
                throw new RuntimeException('Account credential maintenance failed.');
            }
            $rehash = $this->database->prepare(
                'UPDATE users SET password = :replacement '
                . 'WHERE id = :id AND password = :observed'
            );
            $rehash->execute([
                'replacement' => $replacement,
                'id' => (int) $user['id'],
                'observed' => $hash,
            ]);
            if ($rehash->rowCount() !== 1) {
                return false;
            }
        }

        $this->establish($user);
        return true;
    }

    /** @return array<string, mixed>|null */
    public function reloadCurrentUser(): ?array
    {
        SessionManager::start();
        $identity = $_SESSION[self::SESSION_KEY] ?? null;
        $hasLegacyIdentity = isset($_SESSION['user_id'])
            || isset($_SESSION['role'])
            || isset($_SESSION['account_status']);
        if (!is_array($identity)) {
            $this->clearAuthentication($hasLegacyIdentity);
            return null;
        }

        $userId = $identity['id'] ?? null;
        $previousRole = $identity['role'] ?? null;
        $previousAuthVersion = $identity['auth_version'] ?? null;
        if (filter_var($userId, FILTER_VALIDATE_INT) === false
            || (int) $userId < 1
            || filter_var($previousAuthVersion, FILTER_VALIDATE_INT) === false
            || (int) $previousAuthVersion < 1
        ) {
            $this->clearAuthentication(true);
            return null;
        }

        try {
            $statement = $this->database->prepare(
                'SELECT id, name, username, email, phone, address, photo, role, unique_id, '
                . 'account_status, auth_version '
                . 'FROM users WHERE id = :id LIMIT 1'
            );
            $statement->execute(['id' => (int) $userId]);
            $user = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            $this->clearAuthentication(true);
            throw new RuntimeException('Account security metadata is unavailable.', 0, $exception);
        }

        if (!is_array($user)
            || !AuthorizationPolicy::isActive($user)
            || !in_array($user['role'] ?? null, [
                AuthorizationPolicy::USER_ROLE,
                AuthorizationPolicy::ADMIN_ROLE,
            ], true)
        ) {
            $this->clearAuthentication(true);
            return null;
        }

        $user['id'] = (int) $user['id'];
        $user['auth_version'] = (int) $user['auth_version'];
        if ((int) $previousAuthVersion !== $user['auth_version']) {
            $this->clearAuthentication(true);
            return null;
        }
        if (is_string($previousRole) && $previousRole !== $user['role']) {
            SessionManager::regenerateForPrivilegeChange();
            Csrf::rotate();
        }
        $this->writeIdentity($user);

        return $user;
    }

    /** @return array<string, mixed> */
    public function requireUser(): array
    {
        $user = $this->reloadCurrentUser();
        if ($user === null) {
            throw new AuthenticationRequired('Authentication is required.');
        }

        return $user;
    }

    /** @return array<string, mixed> */
    public function requireRole(string|array $roles): array
    {
        $user = $this->requireUser();
        AuthorizationPolicy::requireRole($user, $roles);

        return $user;
    }

    public function isAuthenticated(): bool
    {
        return $this->reloadCurrentUser() !== null;
    }

    /** @return array<string, mixed>|null */
    public function regenerateAfterPrivilegeChange(): ?array
    {
        SessionManager::start();
        SessionManager::regenerateForPrivilegeChange();
        Csrf::rotate();

        return $this->reloadCurrentUser();
    }

    /**
     * Keep the initiating browser signed in after its own authenticated
     * credential change while every session with the previous auth_version is
     * invalidated on its next protected request.
     */
    public function refreshAfterCredentialChange(int $userId): bool
    {
        SessionManager::start();
        $identity = $_SESSION[self::SESSION_KEY] ?? null;
        $previousAuthVersion = is_array($identity)
            ? filter_var($identity['auth_version'] ?? null, FILTER_VALIDATE_INT)
            : false;
        if (!is_array($identity)
            || (int) ($identity['id'] ?? 0) !== $userId
            || $userId < 1
            || !is_int($previousAuthVersion)
            || $previousAuthVersion < 1
            || $previousAuthVersion >= 2147483647
        ) {
            $this->clearAuthentication(true);
            return false;
        }

        try {
            $statement = $this->database->prepare(
                'SELECT id, name, username, email, phone, address, photo, role, unique_id, '
                . 'account_status, auth_version FROM users WHERE id = :id LIMIT 1'
            );
            $statement->execute(['id' => $userId]);
            $user = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            $this->clearAuthentication(true);
            throw new RuntimeException('Account security metadata is unavailable.', 0, $exception);
        }

        if (!is_array($user)
            || !AuthorizationPolicy::isActive($user)
            || !in_array($user['role'] ?? null, [
                AuthorizationPolicy::USER_ROLE,
                AuthorizationPolicy::ADMIN_ROLE,
            ], true)
            || (int) ($user['auth_version'] ?? 0) !== $previousAuthVersion + 1
        ) {
            $this->clearAuthentication(true);
            return false;
        }

        SessionManager::regenerateForPrivilegeChange();
        Csrf::rotate();
        $user['id'] = (int) $user['id'];
        $user['auth_version'] = (int) $user['auth_version'];
        $this->writeIdentity($user);

        return true;
    }

    public function logout(): void
    {
        Csrf::forget();
        SessionManager::destroy();
    }

    /** @param array<string, mixed> $user */
    private function establish(array $user): void
    {
        SessionManager::regenerateForAuthentication();
        Csrf::rotate();
        $user['id'] = (int) $user['id'];
        $this->writeIdentity($user);
    }

    /** @param array<string, mixed> $user */
    private function writeIdentity(array $user): void
    {
        $_SESSION[self::SESSION_KEY] = [
            'id' => (int) $user['id'],
            'role' => (string) $user['role'],
            'account_status' => (string) $user['account_status'],
            'auth_version' => (int) $user['auth_version'],
        ];

        // Compatibility mirrors are refreshed from SQLite, never trusted as
        // authorization inputs by this component.
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['role'] = (string) $user['role'];
        $_SESSION['name'] = (string) ($user['name'] ?? '');
        $_SESSION['unique_id'] = (string) ($user['unique_id'] ?? '');
        $_SESSION['account_status'] = (string) $user['account_status'];
    }

    private function clearAuthentication(bool $regenerate): void
    {
        unset(
            $_SESSION[self::SESSION_KEY],
            $_SESSION['user_id'],
            $_SESSION['role'],
            $_SESSION['name'],
            $_SESSION['unique_id'],
            $_SESSION['account_status']
        );

        if ($regenerate) {
            SessionManager::regenerateForPrivilegeChange();
            Csrf::rotate();
        }
    }
}
