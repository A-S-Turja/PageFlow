<?php

declare(strict_types=1);

namespace PageFlow\Validation;

use ArrayIterator;
use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/** @implements IteratorAggregate<string, list<string>> */
final class ErrorBag implements Countable, IteratorAggregate, JsonSerializable
{
    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @param array<string, string|list<string>> $errors */
    public function __construct(array $errors = [])
    {
        foreach ($errors as $field => $messages) {
            foreach ((array) $messages as $message) {
                $this->add((string) $field, (string) $message);
            }
        }
    }

    public function add(string $field, string $message): self
    {
        if (preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $field) !== 1) {
            throw new InvalidArgumentException('The validation field name is invalid.');
        }

        $message = trim($message);
        if ($message === '' || strlen($message) > 2000) {
            throw new InvalidArgumentException('The validation message is invalid.');
        }

        $this->errors[$field] ??= [];
        $this->errors[$field][] = $message;

        return $this;
    }

    public function has(string $field): bool
    {
        return isset($this->errors[$field]) && $this->errors[$field] !== [];
    }

    public function any(): bool
    {
        return $this->errors !== [];
    }

    public function first(string $field): ?string
    {
        return $this->errors[$field][0] ?? null;
    }

    /** @return list<string> */
    public function get(string $field): array
    {
        return $this->errors[$field] ?? [];
    }

    /** @return array<string, list<string>> */
    public function all(): array
    {
        return $this->errors;
    }

    public function count(): int
    {
        return array_sum(array_map('count', $this->errors));
    }

    /** @return Traversable<string, list<string>> */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->errors);
    }

    /** @return array<string, list<string>> */
    public function jsonSerialize(): array
    {
        return $this->errors;
    }
}
