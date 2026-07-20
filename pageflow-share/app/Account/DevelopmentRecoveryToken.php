<?php

declare(strict_types=1);

namespace PageFlow\Account;

/** A raw token value that can only be created by the development gate. */
final class DevelopmentRecoveryToken
{
    public function __construct(
        private readonly int $accountId,
        #[\SensitiveParameter] private readonly string $rawToken,
        private readonly string $expiresAtUtc
    ) {
    }

    public function accountId(): int
    {
        return $this->accountId;
    }

    public function token(): string
    {
        return $this->rawToken;
    }

    public function expiresAtUtc(): string
    {
        return $this->expiresAtUtc;
    }
}
