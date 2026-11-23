<?php

declare(strict_types=1);

namespace Phrame\Core\Clock;

use DateTimeImmutable;
use DateTimeZone;
use Phrame\Core\Contract\ClockInterface;

final readonly class SystemClock implements ClockInterface
{
    public function __construct(
        private ?DateTimeZone $timezone = null,
    ) {}

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->timezone);
    }
}
