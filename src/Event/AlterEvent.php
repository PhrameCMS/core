<?php

declare(strict_types=1);

namespace PhrameCms\Core\Event;

use Psr\EventDispatcher\StoppableEventInterface;

/**
 * Abstract base event for Drupal-inspired alter hooks supporting stoppable propagation.
 *
 * Subclasses expose mutable domain structures (such as entity schemas, OpenAPI specs,
 * or query plans) that prioritized listeners can modify sequentially and optionally
 * finalize by calling {@see stopPropagation()}.
 */
abstract class AlterEvent implements StoppableEventInterface
{
    private bool $propagationStopped = false;

    public function isPropagationStopped(): bool
    {
        return $this->propagationStopped;
    }

    public function stopPropagation(): void
    {
        $this->propagationStopped = true;
    }
}
