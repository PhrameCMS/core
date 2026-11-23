<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final class SampleService
{
    public static int $instancesCreated = 0;

    public readonly int $sequence;

    public function __construct()
    {
        $this->sequence = ++self::$instancesCreated;
    }
}
