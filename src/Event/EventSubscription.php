<?php

declare(strict_types=1);

namespace PhrameCms\Core\Event;

use InvalidArgumentException;

final readonly class EventSubscription
{
    public function __construct(
        public string $eventClass,
        public string $method,
        public int $priority = 0,
    ) {
        if (ltrim(trim($eventClass), '\\') === '') {
            throw new InvalidArgumentException('Event class name must not be empty.');
        }

        if (trim($method) === '') {
            throw new InvalidArgumentException('Subscriber method name must not be empty.');
        }
    }
}
