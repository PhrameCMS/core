<?php

declare(strict_types=1);

namespace Phrame\Core\Tests\Event\Fixture;

class GrandparentEvent implements DomainEventInterface
{
    public function __construct(
        public readonly string $name,
    ) {}
}
