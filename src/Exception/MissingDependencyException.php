<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

use Throwable;

class MissingDependencyException extends CoreException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $module = null,
        private readonly ?string $missingDependency = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forModule(
        string $module,
        string $missingDependency,
        int $code = 0,
        ?Throwable $previous = null,
    ): self {
        return new self(
            sprintf('Module "%s" requires missing dependency "%s".', $module, $missingDependency),
            $code,
            $previous,
            $module,
            $missingDependency,
        );
    }

    public function module(): ?string
    {
        return $this->module;
    }

    public function missingDependency(): ?string
    {
        return $this->missingDependency;
    }
}
