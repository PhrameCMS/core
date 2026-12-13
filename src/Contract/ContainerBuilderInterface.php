<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

interface ContainerBuilderInterface
{
    public const int PRIORITY_FALLBACK = -1000;
    public const int PRIORITY_DEFAULT = 0;
    public const int PRIORITY_OVERRIDE = 100;

    /**
     * @param list<string> $tags
     */
    public function singleton(
        string $id,
        callable|string $factory,
        array $tags = [],
        int $priority = self::PRIORITY_DEFAULT,
    ): void;

    /**
     * @param list<string> $tags
     */
    public function factory(
        string $id,
        callable|string $factory,
        array $tags = [],
        int $priority = self::PRIORITY_DEFAULT,
    ): void;

    public function alias(
        string $alias,
        string $target,
        int $priority = self::PRIORITY_DEFAULT,
    ): void;

    public function tag(string $id, string $tag, int $priority = 0): void;

    public function untag(string $id, string $tag): void;

    /**
     * Registers a concrete class under its own class-string ID with constructor autowiring.
     *
     * @param class-string $class
     * @param list<string> $tags
     */
    public function autowire(
        string $class,
        array $tags = [],
        bool $shared = true,
        int $priority = self::PRIORITY_DEFAULT,
    ): void;

    /**
     * Registers a decorator callable receiving `($inner, $container)` (`mixed`, `TaggedContainerInterface`)
     * that wraps the resolved service for `$id`.
     *
     * Higher-priority decorators wrap outermost (execute first when the service is invoked);
     * equal-priority ties wrap in registration order (later registration wraps earlier).
     */
    public function decorate(
        string $id,
        callable $decorator,
        int $priority = self::PRIORITY_DEFAULT,
    ): void;

    /**
     * Returns whether `$id` is registered as a definition or resolves through aliases to one.
     */
    public function has(string $id): bool;
}
