<?php

declare(strict_types=1);

namespace PageFlow\Account;

use InvalidArgumentException;
use PageFlow\Security\RateLimiter;

/**
 * Bind the recovery service's narrow throttle contract to the shared abuse
 * limiter without allowing its four independent subjects to share a bucket.
 */
final class RecoveryRateLimiter implements RecoveryThrottle
{
    private const SHARED_SCOPE = 'recovery';

    /** @var array<string, string> */
    private const SUBJECT_NAMESPACES = [
        'account_recovery.request.identity' => 'request.identity',
        'account_recovery.request.client' => 'request.client',
        'account_recovery.consume.token' => 'consume.token',
        'account_recovery.consume.client' => 'consume.client',
    ];

    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public function consume(string $scope, string $subjectHashSha256, int $nowEpoch): bool
    {
        $decision = $this->limiter->consume(
            self::SHARED_SCOPE,
            $this->namespacedSubject($scope, $subjectHashSha256),
            $nowEpoch
        );

        return $decision['allowed'];
    }

    /**
     * Clear only the successful recovery sub-operation's exact subject bucket.
     */
    public function reset(string $scope, string $subjectHashSha256): void
    {
        $this->limiter->reset(
            self::SHARED_SCOPE,
            $this->namespacedSubject($scope, $subjectHashSha256)
        );
    }

    private function namespacedSubject(string $scope, string $subjectHashSha256): string
    {
        $namespace = self::SUBJECT_NAMESPACES[$scope] ?? null;
        if (!is_string($namespace)) {
            throw new InvalidArgumentException('The recovery throttle scope is invalid.');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $subjectHashSha256) !== 1) {
            throw new InvalidArgumentException('The recovery throttle subject is invalid.');
        }

        return 'account-recovery:' . $namespace . ':' . $subjectHashSha256;
    }
}
