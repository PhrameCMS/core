<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

use Throwable;

class OperationNotFoundException extends CoreException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $operation = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forOperation(string $operation, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('Operation "%s" is not registered.', $operation),
            $code,
            $previous,
            $operation,
        );
    }

    public function operation(): ?string
    {
        return $this->operation;
    }
}
