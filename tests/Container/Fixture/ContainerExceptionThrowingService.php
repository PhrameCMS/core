<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

use PhrameCms\Core\Exception\NotFoundException;

final class ContainerExceptionThrowingService
{
    public function __construct(
        public ?SampleService $sample = null,
    ) {
        throw NotFoundException::forService('ctor.missing');
    }
}
