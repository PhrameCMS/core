<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use Throwable;

final class IdempotencyConflictException extends ValidationException
{
    public function __construct(
        string $message = 'Idempotency key has already been used with a different input payload.',
        private readonly ?string $operation = null,
        private readonly ?string $idempotencyKey = null,
        int $code = 0,
        ?Throwable $previous = null,
        ?ValidationResult $result = null,
    ) {
        parent::__construct(
            message: $message,
            code: $code,
            previous: $previous,
            result: $result ?? ValidationResult::invalid([
                new ValidationError(
                    path: '',
                    message: $message,
                    keyword: 'idempotencyKey',
                ),
            ]),
        );
    }

    public static function forKey(
        string $operation,
        string $idempotencyKey,
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        $message = sprintf(
            'Idempotency key "%s" was already used for operation "%s" with a different input payload.',
            $idempotencyKey,
            $operation,
        );

        return new self(
            message: $message,
            operation: $operation,
            idempotencyKey: $idempotencyKey,
            code: $code,
            previous: $previous,
        );
    }

    public function operation(): ?string
    {
        return $this->operation;
    }

    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }
}
