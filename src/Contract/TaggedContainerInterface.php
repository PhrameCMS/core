<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use Psr\Container\ContainerInterface;

interface TaggedContainerInterface extends ContainerInterface
{
    /**
     * Returns services registered under the given tag, ordered by descending priority.
     *
     * @return iterable<int, mixed>
     */
    public function tagged(string $tag): iterable;

    /**
     * Resolves a service by ID and asserts it is an instance of the given type.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    public function getTyped(string $id, string $type): object;

    /**
     * Returns services registered under the given tag in descending priority order,
     * asserting every service is an instance of the given type.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    public function taggedAs(string $tag, string $type): array;
}
