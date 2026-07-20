<?php

declare(strict_types=1);

namespace PageFlow\Account;

/**
 * Delivery is explicit and injected. Implementations must never log the token
 * and should return only after the token has been accepted by a configured
 * delivery channel. Returning false leaves the token unusable.
 */
interface RecoveryTokenDelivery
{
    public function deliver(
        int $accountId,
        string $destinationEmail,
        #[\SensitiveParameter] string $rawToken,
        string $expiresAtUtc
    ): bool;
}
