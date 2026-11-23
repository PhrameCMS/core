<?php

declare(strict_types=1);

namespace Phrame\Core\Tests\Container\Fixture;

final readonly class RequiredArgService
{
    public function __construct(
        public string $name,
    ) {}
}
