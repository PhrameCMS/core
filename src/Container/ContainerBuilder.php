<?php

declare(strict_types=1);

namespace PhrameCms\Core\Container;

use Closure;
use PhrameCms\Core\Contract\ContainerBuilderInterface;

final class ContainerBuilder implements ContainerBuilderInterface
{
    /** @var array<string, ServiceDefinition> */
    private array $definitions = [];

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, array<string, array{id: string, priority: int, order: int}>> */
    private array $tags = [];

    private int $tagOrder = 0;

    /**
     * @param list<string> $tags
     */
    public function singleton(string $id, callable|string $factory, array $tags = []): void
    {
        $this->register($id, $factory, true, $tags);
    }

    /**
     * @param list<string> $tags
     */
    public function factory(string $id, callable|string $factory, array $tags = []): void
    {
        $this->register($id, $factory, false, $tags);
    }

    public function alias(string $alias, string $target): void
    {
        unset($this->definitions[$alias]);
        $this->aliases[$alias] = $target;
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

    /**
     * @param class-string $class
     * @param list<string> $tags
     */
    public function autowire(string $class, array $tags = [], bool $shared = true): void
    {
        $this->registerDefinition($class, $class, $shared, $tags, autowire: true);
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

        return new Container(
            definitions: $this->definitions,
            aliases: $this->aliases,
            tags: $sortedTags,
        );
    }

    /**
     * @param list<string> $tags
     */
    private function register(string $id, callable|string $factory, bool $shared, array $tags): void
    {
        $this->registerDefinition($id, self::normalizeFactory($factory), $shared, $tags, autowire: false);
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
    ): void {
        unset($this->aliases[$id]);
        $this->definitions[$id] = new ServiceDefinition(
            factory: $factory,
            shared: $shared,
            autowire: $autowire,
        );

        foreach ($tags as $tag) {
            $this->tag($id, $tag);
        }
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
