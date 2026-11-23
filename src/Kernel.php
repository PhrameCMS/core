<?php

declare(strict_types=1);

namespace Phrame\Core;

use Phrame\Core\Clock\SystemClock;
use Phrame\Core\Container\ContainerBuilder;
use Phrame\Core\Contract\ClockInterface;
use Phrame\Core\Contract\ModuleInterface;
use Phrame\Core\Contract\TaggedContainerInterface;
use Phrame\Core\Exception\CircularDependencyException;
use Phrame\Core\Exception\CoreException;
use Phrame\Core\Exception\MissingDependencyException;
use Phrame\Core\Module\ModuleResolver;

final class Kernel
{
    /** @var list<ModuleInterface> */
    private readonly array $modules;

    private ?TaggedContainerInterface $container = null;

    private bool $booted = false;

    private bool $booting = false;

    /**
     * @param iterable<ModuleInterface> $modules
     *
     * @throws CoreException If a module name is empty or duplicated
     * @throws MissingDependencyException If a module declares a missing dependency
     * @throws CircularDependencyException If a circular module dependency is detected
     */
    public function __construct(iterable $modules = [])
    {
        $this->modules = (new ModuleResolver())->resolve($modules);
    }

    /**
     * Boots the kernel idempotently using a two-phase lifecycle:
     * 1. Registers core services (`Kernel`, `ClockInterface` via `SystemClock`) and invokes `register()` on all modules in dependency order.
     * 2. Builds the DI container and invokes `boot()` on all modules in dependency order.
     *
     * Calling `boot()` after the kernel is already booted is a safe no-op.
     *
     * @throws CoreException If `boot()` is invoked recursively while booting is already in progress
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        if ($this->booting) {
            throw new CoreException('Kernel boot is already in progress; recursive boot() calls are not allowed.');
        }

        $this->booting = true;

        try {
            $builder = new ContainerBuilder();
            $builder->singleton(self::class, fn(): self => $this);
            $builder->singleton(SystemClock::class, SystemClock::class);
            $builder->alias(ClockInterface::class, SystemClock::class);

            foreach ($this->modules as $module) {
                $module->register($builder);
            }

            $container = $builder->build();

            foreach ($this->modules as $module) {
                $module->boot($container);
            }

            $this->container = $container;
            $this->booted = true;
        } finally {
            $this->booting = false;
        }
    }

    /**
     * Returns the built DI container.
     *
     * Does not auto-boot; throws a `CoreException` if called before `boot()` has completed.
     *
     * @throws CoreException If the kernel has not been booted yet
     */
    public function container(): TaggedContainerInterface
    {
        if ($this->container === null) {
            throw new CoreException('Kernel has not been booted yet. Call Kernel::boot() before accessing the container.');
        }

        return $this->container;
    }

    /**
     * Returns all modules in their resolved topological boot order.
     *
     * @return list<ModuleInterface>
     */
    public function modules(): array
    {
        return $this->modules;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }
}
