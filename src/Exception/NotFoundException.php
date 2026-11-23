<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

use Psr\Container\NotFoundExceptionInterface;
use Throwable;

class NotFoundException extends ContainerException implements NotFoundExceptionInterface
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $serviceId = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forService(string $serviceId, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('Service "%s" was not found in the container.', $serviceId),
            $code,
            $previous,
            $serviceId,
        );
    }

    public function serviceId(): ?string
    {
        return $this->serviceId;
    }
}
