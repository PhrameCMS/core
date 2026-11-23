<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Module\Fixture;

use Closure;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use Psr\Container\ContainerInterface;

final readonly class RecordingModule implements ModuleInterface
{
    /**
     * @param list<string> $dependencies
     * @param (Closure(ContainerBuilderInterface): void)|null $onRegister
     * @param (Closure(ContainerInterface): void)|null $onBoot
     */
    public function __construct(
        private string $name,
        private array $dependencies = [],
        private ?Closure $onRegister = null,
        private ?Closure $onBoot = null,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return $this->dependencies;
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        if ($this->onRegister !== null) {
            ($this->onRegister)($builder);
        }
    }

    public function boot(ContainerInterface $container): void
    {
        if ($this->onBoot !== null) {
            ($this->onBoot)($container);
        }
    }
}
