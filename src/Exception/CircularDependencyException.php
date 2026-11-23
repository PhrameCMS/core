<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

use Throwable;

class CircularDependencyException extends ContainerException
{
    /**
     * @param list<string> $cycle
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly array $cycle = [],
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @param list<string> $cycle
     */
    public static function fromCycle(array $cycle, int $code = 0, ?Throwable $previous = null): self
    {
        $message = $cycle === []
            ? 'Circular dependency detected.'
            : sprintf('Circular dependency detected: %s.', implode(' -> ', $cycle));

        return new self($message, $code, $previous, $cycle);
    }

    /**
     * @return list<string>
     */
    public function cycle(): array
    {
        return $this->cycle;
    }
}
