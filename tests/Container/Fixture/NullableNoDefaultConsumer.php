<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final readonly class NullableNoDefaultConsumer
{
    public function __construct(
        public ?NoConstructorService $optionalService,
        public ?string $optionalLabel,
        public SampleService|NoConstructorService|null $nullableUnion,
    ) {}
}
