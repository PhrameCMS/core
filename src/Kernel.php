<?php

declare(strict_types=1);

namespace Phrame\Core;

use Composer\InstalledVersions;
use Phrame\Core\Audit\NullAuditLogger;
use Phrame\Core\Clock\SystemClock;
use Phrame\Core\Container\ContainerBuilder;
use Phrame\Core\Contract\AuditLoggerInterface;
use Phrame\Core\Contract\IdempotencyStoreInterface;
use Phrame\Core\Contract\ModuleInterface;
use Phrame\Core\Contract\OperationInterface;
use Phrame\Core\Contract\PolicyEnforcerInterface;
use Phrame\Core\Contract\SchemaValidatorInterface;
use Phrame\Core\Contract\TaggedContainerInterface;
use Phrame\Core\Exception\CircularDependencyException;
use Phrame\Core\Exception\CoreException;
use Phrame\Core\Exception\MissingDependencyException;
use Phrame\Core\Module\ModuleResolver;
use Phrame\Core\Operation\InMemoryIdempotencyStore;
use Phrame\Core\Operation\OperationBus;
use Phrame\Core\Operation\OperationRegistry;
use Phrame\Core\Schema\JsonSchemaValidator;
use Phrame\Core\Security\AllowAllPolicyEnforcer;
use Psr\Clock\ClockInterface;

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
     * 1. Registers core services (`Kernel`, `\Psr\Clock\ClockInterface`, `SchemaValidatorInterface`,
     *    `IdempotencyStoreInterface`, `AuditLoggerInterface`, conditional dev-only
     *    `PolicyEnforcerInterface` when `phramecms/user` is not installed, `OperationRegistry`
     *    auto-discovering `phrame.operation`-tagged services, and `OperationBus`) and invokes
     *    `register()` on all modules in dependency order.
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

            $builder->singleton(JsonSchemaValidator::class, JsonSchemaValidator::class);
            $builder->alias(SchemaValidatorInterface::class, JsonSchemaValidator::class);

            $builder->singleton(InMemoryIdempotencyStore::class, InMemoryIdempotencyStore::class);
            $builder->alias(IdempotencyStoreInterface::class, InMemoryIdempotencyStore::class);

            $builder->singleton(NullAuditLogger::class, NullAuditLogger::class);
            $builder->alias(AuditLoggerInterface::class, NullAuditLogger::class);

            if (!InstalledVersions::isInstalled('phramecms/user')) {
                $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
            }

            $builder->singleton(
                OperationRegistry::class,
                static function (TaggedContainerInterface $container): OperationRegistry {
                    $registry = new OperationRegistry();

                    foreach ($container->tagged(OperationRegistry::OPERATION_TAG) as $service) {
                        if (!$service instanceof OperationInterface) {
                            throw new CoreException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                OperationRegistry::OPERATION_TAG,
                                OperationInterface::class,
                                get_debug_type($service),
                            ));
                        }

                        $registry->register($service);
                    }

                    return $registry;
                },
            );

            $builder->singleton(
                OperationBus::class,
                static fn(TaggedContainerInterface $container): OperationBus => new OperationBus(
                    registry: self::resolveTypedService($container, OperationRegistry::class),
                    policyEnforcer: self::resolveTypedService($container, PolicyEnforcerInterface::class),
                    schemaValidator: self::resolveTypedService($container, SchemaValidatorInterface::class),
                    auditLogger: self::resolveTypedService($container, AuditLoggerInterface::class),
                    idempotencyStore: self::resolveTypedService($container, IdempotencyStoreInterface::class),
                    clock: self::resolveTypedService($container, ClockInterface::class),
                ),
            );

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

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTypedService(TaggedContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new CoreException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
