<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Event;

use InvalidArgumentException;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Core\Tests\Event\Fixture\ConcreteEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class EventSubscriptionTest extends TestCase
{
    public function testConstructionWithDefaultAndCustomPriority(): void
    {
        $default = new EventSubscription(ConcreteEvent::class, 'onEvent');
        self::assertSame(ConcreteEvent::class, $default->eventClass);
        self::assertSame('onEvent', $default->method);
        self::assertSame(0, $default->priority);

        $prioritized = new EventSubscription(ConcreteEvent::class, 'onHighPriority', 42);
        self::assertSame(ConcreteEvent::class, $prioritized->eventClass);
        self::assertSame('onHighPriority', $prioritized->method);
        self::assertSame(42, $prioritized->priority);
    }

    public function testIsFinalReadonly(): void
    {
        $reflection = new ReflectionClass(EventSubscription::class);

        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
    }

    #[DataProvider('emptyEventClassProvider')]
    public function testRejectsEmptyEventClass(string $eventClass): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Event class name must not be empty.');

        new EventSubscription($eventClass, 'onEvent');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyEventClassProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'whitespace only' => ['   '];
        yield 'only backslashes' => ['\\'];
        yield 'whitespace and backslashes' => ['  \\\\  '];
    }

    #[DataProvider('emptyMethodProvider')]
    public function testRejectsEmptyMethod(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Subscriber method name must not be empty.');

        new EventSubscription(ConcreteEvent::class, $method);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyMethodProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'whitespace only' => [" \t\n "];
    }
}
