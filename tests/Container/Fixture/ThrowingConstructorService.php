<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

use RuntimeException;

final class ThrowingConstructorService
{
    public function __construct(
        public SampleService $sample,
    ) {
        throw new RuntimeException('constructor exploded');
    }
}
