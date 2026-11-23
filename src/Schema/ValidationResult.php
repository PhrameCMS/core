<?php

declare(strict_types=1);

namespace PhrameCms\Core\Schema;

use InvalidArgumentException;

final readonly class ValidationResult
{
    /**
     * @param list<ValidationError> $errors
     */
    public function __construct(
        public array $errors = [],
    ) {}

    public static function valid(): self
    {
        return new self();
    }

    /**
     * @param list<ValidationError> $errors
     */
    public static function invalid(array $errors): self
    {
        if ($errors === []) {
            throw new InvalidArgumentException('An invalid ValidationResult must contain at least one ValidationError.');
        }

        return new self($errors);
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function errorsByPath(): array
    {
        $grouped = [];

        foreach ($this->errors as $error) {
            $grouped[$error->path][] = $error->message;
        }

        return $grouped;
    }

    /**
     * @return array{valid: bool, errors: list<array{path: string, message: string, keyword?: string}>}
     */
    public function toArray(): array
    {
        return [
            'valid' => $this->isValid(),
            'errors' => array_map(
                static fn(ValidationError $error): array => $error->toArray(),
                $this->errors,
            ),
        ];
    }
}
