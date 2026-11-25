<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final readonly class CycleBeta
{
    public function __construct(
        public CycleAlpha $alpha,
    ) {}
}
