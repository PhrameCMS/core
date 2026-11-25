<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final readonly class UnionRequiredService
{
    public function __construct(
        public SampleService|NoConstructorService $dependency,
    ) {}
}
