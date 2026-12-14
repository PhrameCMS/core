<?php

declare(strict_types=1);

namespace PhrameCms\Core;

use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerAlterModuleInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\MissingDependencyException;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Logging\NullLoggerChannelFactory;
use PhrameCms\Core\Module\ModuleResolver;
use PhrameCms\Core\Operation\InMemoryIdempotencyStore;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\Log\LoggerInterface;

final class Kernel
{
    /** @var list<ModuleInterface> */
    private readonly array $modules;

    private ?TaggedContainerInterface $container = null;

    private bool $booted = false;

    private bool $booting = false;

    /**
     * @param iterable<ModuleInterface> $modules
     * @param bool $auditReadOperations Whether `OperationBus` should emit `AuditRecord` entries for successful
     *                                  read-only (`mutatesState: false`) operations. Defaults to `false`.
     *
     * @throws CoreException If a module name is empty or duplicated
     * @throws MissingDependencyException If a module declares a missing dependency
     * @throws CircularDependencyException If a circular module dependency is detected
     */
    public function __construct(
        iterable $modules = [],
        private readonly bool $auditReadOperations = false,
    ) {
        $this->modules = (new ModuleResolver())->resolve($modules);
    }

    /**
     * Boots the kernel idempotently using a multi-phase lifecycle:
     * 1. Registers core services (`Kernel`, plus fallback defaults at
     *    `ContainerBuilderInterface::PRIORITY_FALLBACK` for `\Psr\Clock\ClockInterface`,
     *    `ListenerProviderInterface` auto-discovering `phrame.event_subscriber`-tagged services,
     *    `EventDispatcherInterface`, `SchemaValidatorInterface`, `IdempotencyStoreInterface`,
     *    `AuditLoggerInterface`, `LogContextStoreInterface`, `LoggerChannelFactoryInterface`,
     *    `\Psr\Log\LoggerInterface`, `OperationRegistry` auto-discovering `phrame.operation`-tagged
     *    services, and `OperationBus`) and invokes `register()` on all modules in dependency order.
     *    `PolicyEnforcerInterface` is intentionally left unbound so authorization fails closed unless
     *    a module registers one.
     * 2. Invokes `alter()` on all modules implementing `ContainerAlterModuleInterface` in dependency order.
     * 3. Builds the DI container and invokes `boot()` on all modules in dependency order.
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
            $fallbackPriority = ContainerBuilderInterface::PRIORITY_FALLBACK;

            $builder->singleton(self::class, fn(): self => $this);
            $builder->singleton(SystemClock::class, SystemClock::class, priority: $fallbackPriority);
            $builder->alias(ClockInterface::class, SystemClock::class, priority: $fallbackPriority);

            $builder->singleton(
                ListenerProvider::class,
                static function (TaggedContainerInterface $container): ListenerProvider {
                    $provider = new ListenerProvider();

                    foreach ($container->taggedAs(EventSubscriberInterface::SERVICE_TAG, EventSubscriberInterface::class) as $service) {
                        foreach ($service->subscriptions() as $subscription) {
                            if (!$subscription instanceof EventSubscription) {
                                throw new CoreException(sprintf(
                                    'Event subscriber "%s" returned invalid subscription of type %s; expected %s.',
                                    $service::class,
                                    get_debug_type($subscription),
                                    EventSubscription::class,
                                ));
                            }

                            $callable = [$service, $subscription->method];

                            if (!method_exists($service, $subscription->method) || !is_callable($callable)) {
                                throw new CoreException(sprintf(
                                    'Event subscriber "%s" does not define a public callable method "%s" for event "%s".',
                                    $service::class,
                                    $subscription->method,
                                    $subscription->eventClass,
                                ));
                            }

                            $provider->addListener($subscription->eventClass, $callable, $subscription->priority);
                        }
                    }

                    return $provider;
                },
                priority: $fallbackPriority,
            );
            $builder->alias(ListenerProviderInterface::class, ListenerProvider::class, priority: $fallbackPriority);

            $builder->singleton(
                EventDispatcher::class,
                static fn(TaggedContainerInterface $container): EventDispatcher => new EventDispatcher(
                    $container->getTyped(ListenerProviderInterface::class, ListenerProviderInterface::class),
                ),
                priority: $fallbackPriority,
            );
            $builder->alias(EventDispatcherInterface::class, EventDispatcher::class, priority: $fallbackPriority);

            $builder->singleton(JsonSchemaValidator::class, JsonSchemaValidator::class, priority: $fallbackPriority);
            $builder->alias(SchemaValidatorInterface::class, JsonSchemaValidator::class, priority: $fallbackPriority);

            $builder->singleton(InMemoryIdempotencyStore::class, InMemoryIdempotencyStore::class, priority: $fallbackPriority);
            $builder->alias(IdempotencyStoreInterface::class, InMemoryIdempotencyStore::class, priority: $fallbackPriority);

            $builder->singleton(NullAuditLogger::class, NullAuditLogger::class, priority: $fallbackPriority);
            $builder->alias(AuditLoggerInterface::class, NullAuditLogger::class, priority: $fallbackPriority);

            $builder->singleton(AmbientLogContextStore::class, AmbientLogContextStore::class, priority: $fallbackPriority);
            $builder->alias(LogContextStoreInterface::class, AmbientLogContextStore::class, priority: $fallbackPriority);

            $builder->singleton(NullLoggerChannelFactory::class, NullLoggerChannelFactory::class, priority: $fallbackPriority);
            $builder->alias(LoggerChannelFactoryInterface::class, NullLoggerChannelFactory::class, priority: $fallbackPriority);

            $builder->singleton(
                LoggerInterface::class,
                static fn(TaggedContainerInterface $container): LoggerInterface => $container->getTyped(
                    LoggerChannelFactoryInterface::class,
                    LoggerChannelFactoryInterface::class,
                )->channel(LoggerChannelFactoryInterface::DEFAULT_CHANNEL),
                priority: $fallbackPriority,
            );

            $builder->singleton(
                OperationRegistry::class,
                static function (TaggedContainerInterface $container): OperationRegistry {
                    $registry = new OperationRegistry();

                    foreach ($container->taggedAs(OperationRegistry::OPERATION_TAG, OperationInterface::class) as $service) {
                        $registry->register($service);
                    }

                    return $registry;
                },
                priority: $fallbackPriority,
            );

            $auditReadOperations = $this->auditReadOperations;

            $builder->singleton(
                OperationBus::class,
                static fn(TaggedContainerInterface $container): OperationBus => new OperationBus(
                    registry: $container->getTyped(OperationRegistry::class, OperationRegistry::class),
                    policyEnforcer: $container->getTyped(PolicyEnforcerInterface::class, PolicyEnforcerInterface::class),
                    schemaValidator: $container->getTyped(SchemaValidatorInterface::class, SchemaValidatorInterface::class),
                    auditLogger: $container->getTyped(AuditLoggerInterface::class, AuditLoggerInterface::class),
                    idempotencyStore: $container->getTyped(IdempotencyStoreInterface::class, IdempotencyStoreInterface::class),
                    clock: $container->getTyped(ClockInterface::class, ClockInterface::class),
                    loggerFactory: $container->getTyped(LoggerChannelFactoryInterface::class, LoggerChannelFactoryInterface::class),
                    logContext: $container->getTyped(LogContextStoreInterface::class, LogContextStoreInterface::class),
                    auditReadOperations: $auditReadOperations,
                ),
                priority: $fallbackPriority,
            );

            foreach ($this->modules as $module) {
                $module->register($builder);
            }

            foreach ($this->modules as $module) {
                if ($module instanceof ContainerAlterModuleInterface) {
                    $module->alter($builder);
                }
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
