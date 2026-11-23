<?php

declare(strict_types=1);

namespace PhrameCms\Core\Container;

use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Exception\NotFoundException;
use Psr\Container\ContainerExceptionInterface;
use Throwable;

final class Container implements TaggedContainerInterface
{
    /** @var array<string, mixed> */
    private array $instances = [];

    /**
     * Active resolution stack preserving insertion order and original string IDs for cycle reporting.
     *
     * @var array<string, string>
     */
    private array $resolving = [];

    /**
     * @param array<string, ServiceDefinition> $definitions
     * @param array<string, string> $aliases
     * @param array<string, list<string>> $tags
     */
    public function __construct(
        private readonly array $definitions = [],
        private readonly array $aliases = [],
        private readonly array $tags = [],
    ) {}

    public function get(string $id): mixed
    {
        $resolvedId = $this->resolveAlias($id);

        if (!array_key_exists($resolvedId, $this->definitions)) {
            throw NotFoundException::forService($resolvedId);
        }

        $definition = $this->definitions[$resolvedId];

        if ($definition->shared && array_key_exists($resolvedId, $this->instances)) {
            return $this->instances[$resolvedId];
        }

        if (isset($this->resolving[$resolvedId])) {
            throw CircularDependencyException::fromCycle($this->extractCycle($this->resolving, $resolvedId));
        }

        $this->resolving[$resolvedId] = $resolvedId;

        try {
            $service = $this->instantiate($resolvedId, $definition);
        } finally {
            unset($this->resolving[$resolvedId]);
        }

        if ($definition->shared) {
            $this->instances[$resolvedId] = $service;
        }

        return $service;
    }

    public function has(string $id): bool
    {
        try {
            $resolvedId = $this->resolveAlias($id);
        } catch (CircularDependencyException) {
            return false;
        }

        return array_key_exists($resolvedId, $this->definitions);
    }

    /**
     * @return list<mixed>
     */
    public function tagged(string $tag): array
    {
        if (!isset($this->tags[$tag])) {
            return [];
        }

        $services = [];

        foreach ($this->tags[$tag] as $serviceId) {
            $services[] = $this->get($serviceId);
        }

        return $services;
    }

    private function resolveAlias(string $id): string
    {
        $current = $id;
        /** @var array<string, string> $visited */
        $visited = [];

        while (isset($this->aliases[$current])) {
            if (isset($visited[$current])) {
                throw CircularDependencyException::fromCycle($this->extractCycle($visited, $current));
            }

            $visited[$current] = $current;
            $current = $this->aliases[$current];
        }

        return $current;
    }

    private function instantiate(string $id, ServiceDefinition $definition): mixed
    {
        $factory = $definition->factory;

        if (is_string($factory)) {
            if (!class_exists($factory)) {
                throw new ContainerException(
                    sprintf('Service "%s" references unknown class "%s".', $id, $factory),
                );
            }

            try {
                return new $factory();
            } catch (ContainerExceptionInterface $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new ContainerException(
                    sprintf('Failed to instantiate service "%s" (%s): %s', $id, $factory, $e->getMessage()),
                    0,
                    $e,
                );
            }
        }

        try {
            return $factory($this);
        } catch (ContainerExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ContainerException(
                sprintf('Failed to resolve service "%s": %s', $id, $e->getMessage()),
                0,
                $e,
            );
        }
    }

    /**
     * @param array<string, string> $chain
     *
     * @return list<string>
     */
    private function extractCycle(array $chain, string $repeatedId): array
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
}
