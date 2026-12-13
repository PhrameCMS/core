<?php

declare(strict_types=1);

namespace PhrameCms\Core\Container;

use Closure;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\ContainerException;

final class ContainerBuilder implements ContainerBuilderInterface
{
    /** @var array<string, ServiceDefinition> */
    private array $definitions = [];

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, int> */
    private array $bindingPriorities = [];

    /** @var array<string, array<string, array{id: string, priority: int, order: int}>> */
    private array $tags = [];

    private int $tagOrder = 0;

    /** @var array<string, list<array{decorator: Closure, priority: int, order: int}>> */
    private array $decorators = [];

    private int $decoratorOrder = 0;

    /**
     * @param list<string> $tags
     */
    public function singleton(
        string $id,
        callable|string $factory,
        array $tags = [],
        int $priority = self::PRIORITY_DEFAULT,
    ): void {
        $this->register($id, $factory, true, $tags, $priority);
    }

    /**
     * @param list<string> $tags
     */
    public function factory(
        string $id,
        callable|string $factory,
        array $tags = [],
        int $priority = self::PRIORITY_DEFAULT,
    ): void {
        $this->register($id, $factory, false, $tags, $priority);
    }

    public function alias(
        string $alias,
        string $target,
        int $priority = self::PRIORITY_DEFAULT,
    ): void {
        if (!$this->canAcceptBinding($alias, $priority)) {
            return;
        }

        unset($this->definitions[$alias]);
        $this->aliases[$alias] = $target;
        $this->bindingPriorities[$alias] = $priority;
    }

    public function tag(string $id, string $tag, int $priority = 0): void
    {
        $existingOrder = $this->tags[$tag][$id]['order'] ?? null;

        $this->tags[$tag][$id] = [
            'id' => $id,
            'priority' => $priority,
            'order' => $existingOrder ?? $this->tagOrder++,
        ];
    }

    public function untag(string $id, string $tag): void
    {
        unset($this->tags[$tag][$id]);
    }

    /**
     * @param class-string $class
     * @param list<string> $tags
     */
    public function autowire(
        string $class,
        array $tags = [],
        bool $shared = true,
        int $priority = self::PRIORITY_DEFAULT,
    ): void {
        $this->registerDefinition($class, $class, $shared, $tags, autowire: true, priority: $priority);
    }

    public function decorate(
        string $id,
        callable $decorator,
        int $priority = self::PRIORITY_DEFAULT,
    ): void {
        $this->decorators[$id][] = [
            'decorator' => Closure::fromCallable($decorator),
            'priority' => $priority,
            'order' => $this->decoratorOrder++,
        ];
    }

    public function has(string $id): bool
    {
        $resolvedId = $this->resolveAliasIfAcyclic($id);

        if ($resolvedId === null) {
            return false;
        }

        return array_key_exists($resolvedId, $this->definitions);
    }

    public function build(): Container
    {
        $sortedTags = [];

        foreach ($this->tags as $tag => $entries) {
            $items = array_values($entries);

            usort(
                $items,
                static fn(array $a, array $b): int => ($b['priority'] <=> $a['priority']) ?: ($a['order'] <=> $b['order']),
            );

            $sortedTags[$tag] = array_map(
                static fn(array $item): string => $item['id'],
                $items,
            );
        }

        $definitions = $this->definitions;
        $aliases = $this->aliases;

        foreach ($this->decorators as $id => $entries) {
            usort(
                $entries,
                static fn(array $a, array $b): int => ($a['priority'] <=> $b['priority']) ?: ($a['order'] <=> $b['order']),
            );

            $sortedDecorators = array_map(
                static fn(array $entry): Closure => $entry['decorator'],
                $entries,
            );

            if (array_key_exists($id, $this->definitions)) {
                $base = $this->definitions[$id];
                $definitions[$id] = new ServiceDefinition(
                    factory: $base->factory,
                    shared: $base->shared,
                    autowire: $base->autowire,
                    decorators: $sortedDecorators,
                );

                continue;
            }

            if (isset($this->aliases[$id])) {
                $resolvedTarget = $this->resolveAliasTargetForDecoration($id);

                if (!array_key_exists($resolvedTarget, $this->definitions)) {
                    throw new ContainerException(sprintf(
                        'Cannot decorate service "%s": alias target "%s" is not registered.',
                        $id,
                        $resolvedTarget,
                    ));
                }

                $immediateTarget = $this->aliases[$id];
                $shared = $this->definitions[$resolvedTarget]->shared;

                unset($aliases[$id]);
                $definitions[$id] = new ServiceDefinition(
                    factory: static fn(TaggedContainerInterface $container): mixed => $container->get($immediateTarget),
                    shared: $shared,
                    autowire: false,
                    decorators: $sortedDecorators,
                );

                continue;
            }

            throw new ContainerException(sprintf(
                'Cannot decorate unregistered service "%s".',
                $id,
            ));
        }

        return new Container(
            definitions: $definitions,
            aliases: $aliases,
            tags: $sortedTags,
        );
    }

    private function canAcceptBinding(string $id, int $priority): bool
    {
        return !isset($this->bindingPriorities[$id]) || $priority >= $this->bindingPriorities[$id];
    }

    /**
     * @param list<string> $tags
     */
    private function register(string $id, callable|string $factory, bool $shared, array $tags, int $priority): void
    {
        $this->registerDefinition($id, self::normalizeFactory($factory), $shared, $tags, autowire: false, priority: $priority);
    }

    /**
     * @param list<string> $tags
     */
    private function registerDefinition(
        string $id,
        Closure|string $factory,
        bool $shared,
        array $tags,
        bool $autowire,
        int $priority,
    ): void {
        if (!$this->canAcceptBinding($id, $priority)) {
            return;
        }

        unset($this->aliases[$id]);
        $this->definitions[$id] = new ServiceDefinition(
            factory: $factory,
            shared: $shared,
            autowire: $autowire,
        );
        $this->bindingPriorities[$id] = $priority;

        foreach ($tags as $tag) {
            $this->tag($id, $tag);
        }
    }

    private function resolveAliasIfAcyclic(string $id): ?string
    {
        $current = $id;
        /** @var array<string, true> $visited */
        $visited = [];

        while (isset($this->aliases[$current])) {
            if (isset($visited[$current])) {
                return null;
            }

            $visited[$current] = true;
            $current = $this->aliases[$current];
        }

        return $current;
    }

    private function resolveAliasTargetForDecoration(string $id): string
    {
        $current = $id;
        /** @var array<string, string> $visited */
        $visited = [];

        while (isset($this->aliases[$current])) {
            if (isset($visited[$current])) {
                throw CircularDependencyException::fromCycle(self::extractCycle($visited, $current));
            }

            $visited[$current] = $current;
            $current = $this->aliases[$current];
        }

        return $current;
    }

    /**
     * @param array<string, string> $chain
     *
     * @return list<string>
     */
    private static function extractCycle(array $chain, string $repeatedId): array
    {
        $cycle = [];
        $collecting = false;

        foreach ($chain as $id) {
            if ($id === $repeatedId) {
                $collecting = true;
            }

            if ($collecting) {
                $cycle[] = $id;
            }
        }

        $cycle[] = $repeatedId;

        return $cycle;
    }

    private static function normalizeFactory(callable|string $factory): Closure|string
    {
        if (is_string($factory)) {
            if (class_exists($factory)) {
                return $factory;
            }

            if (is_callable($factory)) {
                return Closure::fromCallable($factory);
            }

            return $factory;
        }

        return Closure::fromCallable($factory);
    }
}
