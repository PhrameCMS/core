<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use Throwable;

class ValidationException extends CoreException
{
    public function __construct(
        string $message = 'Validation failed.',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ValidationResult $result = new ValidationResult(),
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function fromResult(
        ValidationResult $result,
        ?string $message = null,
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        if ($message === null || $message === '') {
            if ($result->isValid()) {
                $message = 'Validation failed.';
            } else {
                $parts = array_map(
                    static fn(ValidationError $error): string => $error->path !== ''
                        ? sprintf('%s: %s', $error->path, $error->message)
                        : $error->message,
                    $result->errors,
                );
                $message = 'Validation failed: ' . implode('; ', $parts);
            }
        }

        return new self($message, $code, $previous, $result);
    }

    public function validationResult(): ValidationResult
    {
        return $this->result;
    }

    /**
     * @return list<ValidationError>
     */
    public function errors(): array
    {
        return $this->result->errors;
    }

    /**
     * @return array{
     *     message: string,
     *     errors: list<array{path: string, message: string, keyword?: string}>,
     *     errors_by_path: array<string, list<string>>,
     * }
     */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'errors' => $this->result->toArray()['errors'],
            'errors_by_path' => $this->result->errorsByPath(),
        ];
    }
}
