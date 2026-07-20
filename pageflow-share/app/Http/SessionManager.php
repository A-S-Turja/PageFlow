<?php

declare(strict_types=1);

namespace PageFlow\Http;

use RuntimeException;

final class SessionManager
{
    public const DEFAULT_IDLE_LIFETIME = 1800;
    public const DEFAULT_ABSOLUTE_LIFETIME = 43200;

    private const STATE_KEY = '_pageflow_session';
    private const COOKIE_NAME = 'PAGEFLOWSESSID';

    public static function start(
        ?int $idleLifetime = null,
        ?int $absoluteLifetime = null,
        ?int $now = null
    ): void {
        $idleLifetime ??= self::environmentDuration(
            'PAGEFLOW_SESSION_IDLE_SECONDS',
            self::DEFAULT_IDLE_LIFETIME
        );
        $absoluteLifetime ??= self::environmentDuration(
            'PAGEFLOW_SESSION_ABSOLUTE_SECONDS',
            self::DEFAULT_ABSOLUTE_LIFETIME
        );
        self::assertLifetimes($idleLifetime, $absoluteLifetime);
        $now ??= time();

        if (session_status() === PHP_SESSION_DISABLED) {
            throw new RuntimeException('Secure sessions are unavailable.');
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (headers_sent($file, $line)) {
                throw new RuntimeException('The secure session could not be started.');
            }

            self::configureStorage();
            self::requireIniSetting('session.use_strict_mode', '1');
            self::requireIniSetting('session.use_only_cookies', '1');
            self::requireIniSetting('session.use_cookies', '1');
            self::requireIniSetting('session.use_trans_sid', '0');
            self::requireIniSetting('session.cookie_httponly', '1');
            self::requireIniSetting('session.cookie_samesite', 'Lax');
            self::requireIniSetting('session.cookie_secure', self::isHttps() ? '1' : '0');
            self::requireIniSetting('session.cookie_lifetime', (string) $absoluteLifetime);
            self::requireIniSetting('session.gc_maxlifetime', (string) $absoluteLifetime);

            session_name(self::COOKIE_NAME);
            session_set_cookie_params([
                'lifetime' => $absoluteLifetime,
                'path' => '/',
                'domain' => '',
                'secure' => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            if (!session_start()) {
                throw new RuntimeException('The secure session could not be started.');
            }
        }

        self::enforceLifetimes($idleLifetime, $absoluteLifetime, $now);
    }

    public static function regenerateForAuthentication(?int $now = null): void
    {
        self::regenerate(true, $now);
    }

    public static function regenerateForPrivilegeChange(?int $now = null): void
    {
        self::regenerate(false, $now);
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $cookieParameters = session_get_cookie_params();
        $cookieName = session_name();
        $_SESSION = [];

        if (ini_get('session.use_cookies') === '1') {
            setcookie($cookieName, '', [
                'expires' => time() - 42000,
                'path' => $cookieParameters['path'] ?: '/',
                'domain' => $cookieParameters['domain'] ?? '',
                'secure' => (bool) ($cookieParameters['secure'] ?? false),
                'httponly' => (bool) ($cookieParameters['httponly'] ?? true),
                'samesite' => $cookieParameters['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
        session_id('');
    }

    public static function timedOut(): bool
    {
        self::requireActive();

        return ($_SESSION[self::STATE_KEY]['timed_out'] ?? false) === true;
    }

    public static function isHttps(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));

        return ($https !== '' && $https !== 'off' && $https !== '0')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    }

    private static function configureStorage(): void
    {
        $sessionPath = \pageflow_config_string('session_path', 'PAGEFLOW_SESSION_PATH');
        if ($sessionPath === null) {
            throw new RuntimeException('The private session store is unavailable.');
        }

        if (!\pageflow_is_absolute_path($sessionPath)
            || is_link($sessionPath)
            || !is_dir($sessionPath)
        ) {
            throw new RuntimeException('The private session store is unavailable.');
        }

        $canonicalPath = realpath($sessionPath);
        $permissions = fileperms($sessionPath);
        if ($canonicalPath === false
            || $canonicalPath !== $sessionPath
            || \pageflow_path_is_in_repository($canonicalPath)
            || !is_readable($canonicalPath)
            || !is_writable($canonicalPath)
            || $permissions === false
            || ($permissions & 0777) !== 0700
        ) {
            throw new RuntimeException('The private session store is unavailable.');
        }

        if (session_save_path($canonicalPath) === false) {
            throw new RuntimeException('The private session store is unavailable.');
        }
    }

    private static function enforceLifetimes(
        int $idleLifetime,
        int $absoluteLifetime,
        int $now
    ): void {
        $state = $_SESSION[self::STATE_KEY] ?? null;
        if (!is_array($state)) {
            $_SESSION[self::STATE_KEY] = [
                'started_at' => $now,
                'last_seen_at' => $now,
                'timed_out' => false,
            ];
            return;
        }

        $startedAt = $state['started_at'] ?? null;
        $lastSeenAt = $state['last_seen_at'] ?? null;
        if (!is_int($startedAt) || !is_int($lastSeenAt)
            || $startedAt > $now || $lastSeenAt > $now
        ) {
            self::rotateToAnonymous($now, true);
            return;
        }

        if (($now - $startedAt) >= $absoluteLifetime
            || ($now - $lastSeenAt) >= $idleLifetime
        ) {
            self::rotateToAnonymous($now, true);
            return;
        }

        $_SESSION[self::STATE_KEY]['last_seen_at'] = $now;
        $_SESSION[self::STATE_KEY]['timed_out'] = false;
    }

    private static function regenerate(bool $resetAbsoluteLifetime, ?int $now): void
    {
        self::requireActive();
        $now ??= time();
        $startedAt = $_SESSION[self::STATE_KEY]['started_at'] ?? $now;

        if (!session_regenerate_id(true)) {
            throw new RuntimeException('The secure session could not be regenerated.');
        }

        $_SESSION[self::STATE_KEY] = [
            'started_at' => $resetAbsoluteLifetime || !is_int($startedAt) ? $now : $startedAt,
            'last_seen_at' => $now,
            'timed_out' => false,
        ];
    }

    private static function rotateToAnonymous(int $now, bool $timedOut): void
    {
        $_SESSION = [];
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('The secure session could not be regenerated.');
        }

        $_SESSION[self::STATE_KEY] = [
            'started_at' => $now,
            'last_seen_at' => $now,
            'timed_out' => $timedOut,
        ];
    }

    private static function requireActive(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException('The secure session has not been started.');
        }
    }

    private static function assertLifetimes(int $idleLifetime, int $absoluteLifetime): void
    {
        if ($idleLifetime < 60
            || $absoluteLifetime < $idleLifetime
            || $absoluteLifetime > 604800
        ) {
            throw new RuntimeException('The session lifetime configuration is invalid.');
        }
    }

    private static function environmentDuration(string $name, int $default): int
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            return $default;
        }

        if (!preg_match('/^[0-9]+$/D', $value)) {
            throw new RuntimeException('The session lifetime configuration is invalid.');
        }

        return (int) $value;
    }

    private static function requireIniSetting(string $name, string $value): void
    {
        if (ini_set($name, $value) === false) {
            throw new RuntimeException('Secure sessions could not be configured.');
        }
    }
}
