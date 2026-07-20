<?php

declare(strict_types=1);

namespace PageFlow\Account;

/**
 * Narrow adapter boundary for the shared abuse limiter introduced later.
 * Subjects are already SHA-256 digests; implementations must not require or
 * persist the submitted email address, client address, or raw recovery token.
 */
interface RecoveryThrottle
{
    public function consume(string $scope, string $subjectHashSha256, int $nowEpoch): bool;
}
