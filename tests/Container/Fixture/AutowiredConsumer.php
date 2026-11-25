<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

use Psr\Clock\ClockInterface;

final readonly class AutowiredConsumer
{
    public function __construct(
        public ClockInterface $clock,
        public SampleService $sample,
        public ?NoConstructorService $optionalService = null,
        public ?RequiredArgService $nullableUnregistered = null,
        public string $label = 'default-label',
        public ?string $nullableScalar = null,
    ) {}
}
