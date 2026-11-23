<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

use Throwable;

class AuthorizationException extends CoreException
{
    /**
     * @param list<string> $requiredPermissions
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $actorId = null,
        private readonly ?string $operation = null,
        private readonly array $requiredPermissions = [],
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @param list<string> $requiredPermissions
     */
    public static function denied(
        string $actorId,
        string $operation,
        array $requiredPermissions = [],
        ?string $reason = null,
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        $message = sprintf('Actor "%s" is not authorized to execute operation "%s".', $actorId, $operation);

        if ($requiredPermissions !== []) {
            $message .= sprintf(' Required permissions: %s.', implode(', ', $requiredPermissions));
        }

        if ($reason !== null && $reason !== '') {
            $message .= ' ' . $reason;
        }

        return new self($message, $code, $previous, $actorId, $operation, $requiredPermissions);
    }

    public function actorId(): ?string
    {
        return $this->actorId;
    }

    public function operation(): ?string
    {
        return $this->operation;
    }

    /**
     * @return list<string>
     */
    public function requiredPermissions(): array
    {
        return $this->requiredPermissions;
    }
}
