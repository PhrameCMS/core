<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Clock;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Clock\SystemClock;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class SystemClockTest extends TestCase
{
    public function testImplementsClockInterfaceAndReturnsCurrentTime(): void
    {
        $clock = new SystemClock();
        $before = new DateTimeImmutable();
        $now = $clock->now();
        $after = new DateTimeImmutable();

        self::assertInstanceOf(ClockInterface::class, $clock);
        self::assertInstanceOf(DateTimeImmutable::class, $now);
        self::assertGreaterThanOrEqual($before->getTimestamp(), $now->getTimestamp());
        self::assertLessThanOrEqual($after->getTimestamp(), $now->getTimestamp());
    }

    public function testRespectsConfiguredTimezone(): void
    {
        $utcClock = new SystemClock(new DateTimeZone('UTC'));
        $tokyoClock = new SystemClock(new DateTimeZone('Asia/Tokyo'));

        self::assertSame('UTC', $utcClock->now()->getTimezone()->getName());
        self::assertSame('Asia/Tokyo', $tokyoClock->now()->getTimezone()->getName());
    }
}
