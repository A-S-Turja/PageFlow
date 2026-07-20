<?php

declare(strict_types=1);

namespace PageFlow\Account;

use RuntimeException;

final class RecoveryPasswordRejected extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('The replacement password is invalid.');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
