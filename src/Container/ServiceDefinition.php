<?php

declare(strict_types=1);

namespace Phrame\Core\Container;

use Closure;

/**
 * @internal
 */
final readonly class ServiceDefinition
{
    public function __construct(
        public Closure|string $factory,
        public bool $shared,
    ) {}
}
