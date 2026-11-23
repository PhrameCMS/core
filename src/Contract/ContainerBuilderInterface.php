<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

interface ContainerBuilderInterface
{
    /**
     * @param list<string> $tags
     */
    public function singleton(string $id, callable|string $factory, array $tags = []): void;

    /**
     * @param list<string> $tags
     */
    public function factory(string $id, callable|string $factory, array $tags = []): void;

    public function alias(string $alias, string $target): void;

    public function tag(string $id, string $tag, int $priority = 0): void;
}
