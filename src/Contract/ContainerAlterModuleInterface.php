<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

/**
 * Opt-in extension of ModuleInterface invoked after every module's `register()` pass
 * and before the DI container is built.
 *
 * Ideal for inspecting the finalized builder (`$builder->has(...)`), conditionally
 * registering fallbacks or decorators for optional modules, or calling `$builder->untag(...)`.
 */
interface ContainerAlterModuleInterface extends ModuleInterface
{
    public function alter(ContainerBuilderInterface $builder): void;
}
