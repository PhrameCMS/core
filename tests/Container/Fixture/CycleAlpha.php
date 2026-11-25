<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final readonly class CycleAlpha
{
    public function __construct(
        public CycleBeta $beta,
    ) {}
}
