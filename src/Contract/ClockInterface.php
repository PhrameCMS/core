<?php

declare(strict_types=1);

namespace Phrame\Core\Contract;

use DateTimeImmutable;

interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
