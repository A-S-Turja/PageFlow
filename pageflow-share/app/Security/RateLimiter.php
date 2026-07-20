<?php

declare(strict_types=1);

namespace PageFlow\Security;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Atomic fixed-window rate limits backed by SQLite.
 *
 * Subjects are never persisted. A deployment-private secret turns each
 * scope/subject pair into an opaque HMAC key before SQLite sees it.
 */
final class RateLimiter
{
    /** @var array<string, array{limit: int, window: int, block: int}> */
    private const DEFAULT_POLICIES = [
        'login' => ['limit' => 5, 'window' => 300, 'block' => 900],
        'registration' => ['limit' => 3, 'window' => 3600, 'block' => 3600],
        'recovery' => ['limit' => 3, 'window' => 3600, 'block' => 3600],
        'comments' => ['limit' => 20, 'window' => 300, 'block' => 300],
        'reactions' => ['limit' => 60, 'window' => 60, 'block' => 60],
        'messages' => ['limit' => 10, 'window' => 600, 'block' => 600],
    ];

    /** @var array<string, array{limit: int, window: int, block: int}> */
    private readonly array $policies;

    /**
     * @param array<string, array{limit: int, window: int, block: int}>|null $policies
     */
    public function __construct(
        private readonly PDO $database,
        private readonly string $secret,
        ?array $policies = null
    ) {
        if (strlen($secret) < 32 || count(array_unique(str_split($secret))) < 12
        ) {
            throw new InvalidArgumentException('The rate-limit secret must contain at least 32 bytes.');
        }
        $this->policies = $this->validatePolicies($policies ?? self::DEFAULT_POLICIES);
    }

    /**
     * @return array{allowed: bool, limit: int, remaining: int, retry_after: int, reset_at: int}
     */
    public function consume(string $scope, string $subject, ?int $now = null, int $cost = 1): array
    {
        $policy = $this->policy($scope);
        $subject = $this->normalizeSubject($subject);
        $now ??= time();
        if ($now < 0 || $now > PHP_INT_MAX - 2592000
            || $cost < 1 || $cost > $policy['limit']
        ) {
            throw new InvalidArgumentException('The rate-limit request is invalid.');
        }
        $key = $this->bucketKey($scope, $subject);

        return $this->immediateTransaction(function () use ($scope, $policy, $key, $now, $cost): array {
            $this->pruneInsideTransaction($now, 100);
            $statement = $this->database->prepare(
                'SELECT window_started_at, window_expires_at, hit_count, blocked_until, expires_at '
                . 'FROM rate_limit_buckets WHERE bucket_key_sha256 = :bucket_key LIMIT 1'
            );
            $statement->execute(['bucket_key' => $key]);
            $bucket = $statement->fetch(PDO::FETCH_ASSOC);
            $statement->closeCursor();

            if (is_array($bucket) && (int) $bucket['blocked_until'] > $now) {
                $hits = min((int) $bucket['hit_count'] + $cost, $policy['limit'] + 1000000);
                $blockedUntil = (int) $bucket['blocked_until'];
                $update = $this->database->prepare(
                    'UPDATE rate_limit_buckets SET hit_count = :hit_count, updated_at = :updated_at '
                    . 'WHERE bucket_key_sha256 = :bucket_key'
                );
                $update->execute(['hit_count' => $hits, 'updated_at' => $now, 'bucket_key' => $key]);
                return $this->decision(false, $policy['limit'], 0, $blockedUntil, $now);
            }

            if (!is_array($bucket) || (int) $bucket['window_expires_at'] <= $now) {
                $windowExpires = $now + $policy['window'];
                $hits = $cost;
                $allowed = $hits <= $policy['limit'];
                $blockedUntil = $allowed ? 0 : max($windowExpires, $now + $policy['block']);
                $expires = max($windowExpires, $blockedUntil);
                $upsert = $this->database->prepare(
                    'INSERT INTO rate_limit_buckets '
                    . '(bucket_key_sha256, scope, window_started_at, window_expires_at, hit_count, '
                    . 'blocked_until, expires_at, updated_at) VALUES '
                    . '(:bucket_key, :scope, :started_at, :window_expires, :hit_count, '
                    . ':blocked_until, :expires_at, :updated_at) '
                    . 'ON CONFLICT(bucket_key_sha256) DO UPDATE SET '
                    . 'scope = excluded.scope, window_started_at = excluded.window_started_at, '
                    . 'window_expires_at = excluded.window_expires_at, hit_count = excluded.hit_count, '
                    . 'blocked_until = excluded.blocked_until, expires_at = excluded.expires_at, '
                    . 'updated_at = excluded.updated_at'
                );
                $upsert->execute([
                    'bucket_key' => $key,
                    'scope' => $scope,
                    'started_at' => $now,
                    'window_expires' => $windowExpires,
                    'hit_count' => $hits,
                    'blocked_until' => $blockedUntil,
                    'expires_at' => $expires,
                    'updated_at' => $now,
                ]);
                return $this->decision(
                    $allowed,
                    $policy['limit'],
                    max(0, $policy['limit'] - $hits),
                    $allowed ? $windowExpires : $blockedUntil,
                    $now
                );
            }

            $hits = min((int) $bucket['hit_count'] + $cost, $policy['limit'] + 1000000);
            $windowExpires = (int) $bucket['window_expires_at'];
            $allowed = $hits <= $policy['limit'];
            $blockedUntil = $allowed ? 0 : max($windowExpires, $now + $policy['block']);
            $expires = max($windowExpires, $blockedUntil);
            $update = $this->database->prepare(
                'UPDATE rate_limit_buckets SET hit_count = :hit_count, blocked_until = :blocked_until, '
                . 'expires_at = :expires_at, updated_at = :updated_at '
                . 'WHERE bucket_key_sha256 = :bucket_key'
            );
            $update->execute([
                'hit_count' => $hits,
                'blocked_until' => $blockedUntil,
                'expires_at' => $expires,
                'updated_at' => $now,
                'bucket_key' => $key,
            ]);

            return $this->decision(
                $allowed,
                $policy['limit'],
                max(0, $policy['limit'] - $hits),
                $allowed ? $windowExpires : $blockedUntil,
                $now
            );
        });
    }

    public function reset(string $scope, string $subject): void
    {
        $this->policy($scope);
        $key = $this->bucketKey($scope, $this->normalizeSubject($subject));
        $this->immediateTransaction(function () use ($key): void {
            $statement = $this->database->prepare(
                'DELETE FROM rate_limit_buckets WHERE bucket_key_sha256 = :bucket_key'
            );
            $statement->execute(['bucket_key' => $key]);
        });
    }

    public function prune(?int $now = null, int $maximumRows = 1000): int
    {
        $now ??= time();
        if ($now < 0 || $maximumRows < 1 || $maximumRows > 10000) {
            throw new InvalidArgumentException('The rate-limit prune request is invalid.');
        }
        return $this->immediateTransaction(
            fn (): int => $this->pruneInsideTransaction($now, $maximumRows)
        );
    }

    /** @return array{allowed: bool, limit: int, remaining: int, retry_after: int, reset_at: int} */
    private function decision(
        bool $allowed,
        int $limit,
        int $remaining,
        int $resetAt,
        int $now
    ): array {
        return [
            'allowed' => $allowed,
            'limit' => $limit,
            'remaining' => $remaining,
            'retry_after' => $allowed ? 0 : max(1, $resetAt - $now),
            'reset_at' => $resetAt,
        ];
    }

    private function bucketKey(string $scope, string $subject): string
    {
        return hash_hmac('sha256', $scope . "\0" . $subject, $this->secret);
    }

    private function normalizeSubject(string $subject): string
    {
        $subject = strtolower(trim($subject));
        if ($subject === '' || strlen($subject) > 512 || str_contains($subject, "\0")
            || preg_match('//u', $subject) !== 1
        ) {
            throw new InvalidArgumentException('The rate-limit subject is invalid.');
        }
        return $subject;
    }

    /** @return array{limit: int, window: int, block: int} */
    private function policy(string $scope): array
    {
        if (!array_key_exists($scope, $this->policies)) {
            throw new InvalidArgumentException('The rate-limit scope is invalid.');
        }
        return $this->policies[$scope];
    }

    /**
     * @param array<string, array{limit: int, window: int, block: int}> $policies
     * @return array<string, array{limit: int, window: int, block: int}>
     */
    private function validatePolicies(array $policies): array
    {
        $policyScopes = array_keys($policies);
        $requiredScopes = array_keys(self::DEFAULT_POLICIES);
        sort($policyScopes, SORT_STRING);
        sort($requiredScopes, SORT_STRING);
        if ($policyScopes !== $requiredScopes) {
            throw new InvalidArgumentException('The rate-limit policies are invalid.');
        }
        foreach ($policies as $scope => $policy) {
            $keys = array_keys($policy);
            sort($keys, SORT_STRING);
            if (!array_key_exists($scope, self::DEFAULT_POLICIES)
                || $keys !== ['block', 'limit', 'window']
                || $policy['limit'] < 1 || $policy['limit'] > 10000
                || $policy['window'] < 1 || $policy['window'] > 2592000
                || $policy['block'] < 0 || $policy['block'] > 2592000
            ) {
                throw new InvalidArgumentException('The rate-limit policies are invalid.');
            }
        }
        return $policies;
    }

    private function pruneInsideTransaction(int $now, int $maximumRows): int
    {
        $statement = $this->database->prepare(
            'DELETE FROM rate_limit_buckets WHERE bucket_key_sha256 IN ('
            . 'SELECT bucket_key_sha256 FROM rate_limit_buckets WHERE expires_at <= :expires_at '
            . 'ORDER BY expires_at ASC, bucket_key_sha256 ASC LIMIT :maximum_rows)'
        );
        $statement->bindValue(':expires_at', $now, PDO::PARAM_INT);
        $statement->bindValue(':maximum_rows', $maximumRows, PDO::PARAM_INT);
        $statement->execute();
        return $statement->rowCount();
    }

    /** @template T @param callable(): T $operation @return T */
    private function immediateTransaction(callable $operation): mixed
    {
        if ($this->database->inTransaction()) {
            throw new RuntimeException('Rate limiting requires an independent SQLite transaction.');
        }
        try {
            $this->database->exec('BEGIN IMMEDIATE');
            $result = $operation();
            $this->database->exec('COMMIT');
            return $result;
        } catch (Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->exec('ROLLBACK');
            }
            throw $exception;
        }
    }
}
