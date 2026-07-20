<?php

declare(strict_types=1);

namespace PageFlow\Admin;

use RuntimeException;

final class ContentInputInvalid extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('The submitted content is invalid.');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
