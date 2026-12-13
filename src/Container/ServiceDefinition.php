<?php

declare(strict_types=1);

namespace PhrameCms\Core\Container;

use Closure;

/**
 * @internal
 */
final readonly class ServiceDefinition
{
    /**
     * @param list<Closure> $decorators
     */
    public function __construct(
        public Closure|string $factory,
        public bool $shared,
        public bool $autowire = false,
        public array $decorators = [],
    ) {}
}
