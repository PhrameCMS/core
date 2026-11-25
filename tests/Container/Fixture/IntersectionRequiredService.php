<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

use Countable;
use Iterator;

final readonly class IntersectionRequiredService
{
    /**
     * @param Countable&Iterator<mixed, mixed> $dependency
     */
    public function __construct(
        public Countable&Iterator $dependency,
    ) {}
}
