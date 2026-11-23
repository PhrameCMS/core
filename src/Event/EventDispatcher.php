<?php

declare(strict_types=1);

namespace PhrameCms\Core\Event;

use PhrameCms\Core\Exception\CoreException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;

final readonly class EventDispatcher implements EventDispatcherInterface
{
    public function __construct(
        private ListenerProviderInterface $listenerProvider,
    ) {}

    /**
     * Dispatches an event to all listeners returned by the listener provider.
     *
     * Halts propagation immediately if the event implements
     * {@see StoppableEventInterface} and {@see StoppableEventInterface::isPropagationStopped()}
     * returns true.
     *
     * @template T of object
     *
     * @param T $event
     *
     * @return T
     *
     * @throws CoreException If the listener provider yields a non-callable value
     */
    public function dispatch(object $event): object
    {
        if ($event instanceof StoppableEventInterface && $event->isPropagationStopped()) {
            return $event;
        }

        foreach ($this->listenerProvider->getListenersForEvent($event) as $listener) {
            if (!is_callable($listener)) {
                throw new CoreException(
                    sprintf(
                        'Listener provider "%s" returned a non-callable listener of type "%s" for event "%s".',
                        $this->listenerProvider::class,
                        get_debug_type($listener),
                        $event::class,
                    ),
                );
            }

            $listener($event);

            if ($event instanceof StoppableEventInterface && $event->isPropagationStopped()) {
                break;
            }
        }

        return $event;
    }
}
