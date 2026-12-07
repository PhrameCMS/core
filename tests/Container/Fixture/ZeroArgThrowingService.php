<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

use RuntimeException;

final class ZeroArgThrowingService
{
    public function __construct()
    {
        throw new RuntimeException('direct constructor exploded');
    }
}
