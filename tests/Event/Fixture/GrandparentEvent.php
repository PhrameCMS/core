<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Event\Fixture;

class GrandparentEvent implements DomainEventInterface
{
    public function __construct(
        public readonly string $name,
    ) {}
}
