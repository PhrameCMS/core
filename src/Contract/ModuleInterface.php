<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use Psr\Container\ContainerInterface;

interface ModuleInterface
{
    public function name(): string;

    /**
     * @return list<string>
     */
    public function dependencies(): array;

    public function register(ContainerBuilderInterface $builder): void;

    public function boot(ContainerInterface $container): void;
}
