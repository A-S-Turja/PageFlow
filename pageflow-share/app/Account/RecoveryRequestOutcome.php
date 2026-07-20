<?php

declare(strict_types=1);

namespace PageFlow\Account;

/** Public request result with deliberately no account or token state. */
final class RecoveryRequestOutcome
{
    public const GENERIC_MESSAGE =
        'If an eligible account matches, recovery instructions will be made available.';

    public function message(): string
    {
        return self::GENERIC_MESSAGE;
    }
}
