<?php

declare(strict_types=1);

namespace PhrameCms\Core\Event;

use InvalidArgumentException;
use Psr\EventDispatcher\ListenerProviderInterface;

final class ListenerProvider implements ListenerProviderInterface
{
    /** @var array<string, list<array{listener: callable, priority: int, order: int}>> */
    private array $listeners = [];

    /** @var array<class-string, list<callable>> */
    private array $resolvedCache = [];

    private int $registrationOrder = 0;

    /**
     * Registers a listener for an event class or interface.
     *
     * Listeners are returned in descending priority order, breaking ties in FIFO
     * registration order.
     */
    public function addListener(string $eventClass, callable $listener, int $priority = 0): void
    {
        $normalized = self::normalizeEventClass($eventClass);

        if ($normalized === '') {
            throw new InvalidArgumentException('Event class name must not be empty.');
        }

        $this->listeners[$normalized][] = [
            'listener' => $listener,
            'priority' => $priority,
            'order' => $this->registrationOrder++,
        ];

        $this->resolvedCache = [];
    }

    /**
     * Returns all listeners matching the event's concrete class, parent classes,
     * and implemented interfaces, ordered by descending priority (FIFO on ties).
     *
     * @return list<callable>
     */
    public function getListenersForEvent(object $event): array
    {
        $eventClass = $event::class;

        if (isset($this->resolvedCache[$eventClass])) {
            return $this->resolvedCache[$eventClass];
        }

        $matched = [];

        foreach ($this->candidateTypes($event) as $type) {
            $normalized = strtolower($type);

            if (!isset($this->listeners[$normalized])) {
                continue;
            }

            foreach ($this->listeners[$normalized] as $entry) {
                $matched[] = $entry;
            }
        }

        if ($matched === []) {
            return $this->resolvedCache[$eventClass] = [];
        }

        usort(
            $matched,
            static fn(array $a, array $b): int => ($b['priority'] <=> $a['priority']) ?: ($a['order'] <=> $b['order']),
        );

        return $this->resolvedCache[$eventClass] = array_map(
            static fn(array $entry): callable => $entry['listener'],
            $matched,
        );
    }

    /**
     * @return list<class-string>
     */
    private function candidateTypes(object $event): array
    {
        return [
            $event::class,
            ...array_values(class_parents($event)),
            ...array_values(class_implements($event)),
        ];
    }

    private static function normalizeEventClass(string $eventClass): string
    {
        return strtolower(ltrim(trim($eventClass), '\\'));
    }
}
