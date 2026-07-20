<?php

declare(strict_types=1);

namespace PageFlow\Security;

use RuntimeException;

final class AuthorizationDenied extends RuntimeException
{
}

final class AuthorizationPolicy
{
    public const ACTIVE_STATUS = 'active';
    public const USER_ROLE = 'user';
    public const ADMIN_ROLE = 'admin';

    /** @param array<string, mixed> $user */
    public static function isActive(array $user): bool
    {
        return ($user['account_status'] ?? null) === self::ACTIVE_STATUS;
    }

    /** @param array<string, mixed> $user */
    public static function hasRole(array $user, string|array $roles): bool
    {
        $roles = (array) $roles;

        return self::isActive($user)
            && is_string($user['role'] ?? null)
            && in_array($user['role'], $roles, true);
    }

    /** @param array<string, mixed> $user */
    public static function requireRole(array $user, string|array $roles): void
    {
        if (!self::hasRole($user, $roles)) {
            throw new AuthorizationDenied('This account is not authorized for the action.');
        }
    }

    /** @param array<string, mixed> $user */
    public static function ownsOrHasRole(
        array $user,
        int $ownerId,
        string $role = self::ADMIN_ROLE
    ): bool {
        return self::isActive($user)
            && ((int) ($user['id'] ?? 0) === $ownerId || self::hasRole($user, $role));
    }
}
