<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests;

use DateTimeImmutable;
use Closure;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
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
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\MissingDependencyException;
use PhrameCms\Core\Exception\NotFoundException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Logging\NullLoggerChannelFactory;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\InMemoryIdempotencyStore;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Core\Tests\Event\Fixture\ConcreteEvent;
use PhrameCms\Core\Tests\Event\Fixture\SchemaAlterEvent;
use PhrameCms\Core\Tests\Module\Fixture\RecordingModule;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;

final class KernelTest extends TestCase
{
    public function testDiamondDependencyGraphRunsTwoPhaseLifecycleInDependencyOrder(): void
    {
        /** @var list<string> $events */
        $events = [];

        $kernel = new Kernel([
            $this->createLifecycleModule('D', ['B', 'C'], $events),
            $this->createLifecycleModule('B', ['A'], $events),
            $this->createLifecycleModule('C', ['A'], $events),
            $this->createLifecycleModule('A', [], $events),
        ]);

        self::assertFalse($kernel->isBooted());
        self::assertSame(
            ['A', 'B', 'C', 'D'],
            array_map(static fn(ModuleInterface $m): string => $m->name(), $kernel->modules()),
        );

        $kernel->boot();

        self::assertTrue($kernel->isBooted());
        self::assertSame(
            [
                'register:A',
                'register:B',
                'register:C',
                'register:D',
                'boot:A',
                'boot:B',
                'boot:C',
                'boot:D',
            ],
            $events,
        );

        $container = $kernel->container();
        self::assertInstanceOf(TaggedContainerInterface::class, $container);
        self::assertSame(
            ['value:A', 'value:B', 'value:C', 'value:D'],
            iterator_to_array($container->tagged('module.service'), false),
        );
    }

    public function testBootIsIdempotentAndDoesNotDoubleBootModules(): void
    {
        $registerCount = 0;
        $bootCount = 0;

        $kernel = new Kernel([
            new RecordingModule(
                name: 'alpha',
                onRegister: static function () use (&$registerCount): void {
                    ++$registerCount;
                },
                onBoot: static function () use (&$bootCount): void {
                    ++$bootCount;
                },
            ),
        ]);

        $kernel->boot();
        $firstContainer = $kernel->container();

        $kernel->boot();
        $secondContainer = $kernel->container();

        self::assertTrue($kernel->isBooted());
        self::assertSame(1, $registerCount);
        self::assertSame(1, $bootCount);
        self::assertSame($firstContainer, $secondContainer);
    }

    public function testContainerBeforeBootThrowsClearCoreException(): void
    {
        $kernel = new Kernel([new RecordingModule('alpha')]);

        self::assertFalse($kernel->isBooted());

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Kernel has not been booted yet. Call Kernel::boot() before accessing the container.');

        $kernel->container();
    }

    public function testRegistersKernelAndSystemClockByDefault(): void
    {
        $kernel = new Kernel();
        $kernel->boot();

        $container = $kernel->container();

        self::assertTrue($container->has(Kernel::class));
        self::assertSame($kernel, $container->get(Kernel::class));

        self::assertTrue($container->has(ClockInterface::class));
        self::assertTrue($container->has(SystemClock::class));

        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(SystemClock::class, $clock);
        self::assertSame($clock, $container->get(SystemClock::class));
        self::assertInstanceOf(DateTimeImmutable::class, $clock->now());
    }

    public function testModuleCanOverrideDefaultClockService(): void
    {
        $fixedTime = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $customClock = new readonly class ($fixedTime) implements ClockInterface {
            public function __construct(private DateTimeImmutable $fixed) {}

            public function now(): DateTimeImmutable
            {
                return $this->fixed;
            }
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'clock-override',
                onRegister: static function (ContainerBuilderInterface $builder) use ($customClock): void {
                    $builder->singleton(ClockInterface::class, static fn(): ClockInterface => $customClock);
                },
            ),
        ]);

        $kernel->boot();

        $resolvedClock = $kernel->container()->get(ClockInterface::class);
        self::assertSame($customClock, $resolvedClock);
        self::assertSame($fixedTime, $resolvedClock->now());
    }

    public function testPropagatesMissingDependencyException(): void
    {
        $this->expectException(MissingDependencyException::class);
        $this->expectExceptionMessage('Module "child" requires missing dependency "missing-parent".');

        new Kernel([new RecordingModule('child', ['missing-parent'])]);
    }

    public function testPropagatesCircularDependencyException(): void
    {
        $this->expectException(CircularDependencyException::class);
        $this->expectExceptionMessage('A -> B -> A');

        new Kernel([
            new RecordingModule('A', ['B']),
            new RecordingModule('B', ['A']),
        ]);
    }

    public function testPropagatesDuplicateModuleException(): void
    {
        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Duplicate module name "dup".');

        new Kernel([
            new RecordingModule('dup'),
            new RecordingModule('dup'),
        ]);
    }

    public function testRecursiveBootCallThrowsCoreExceptionAndLeavesKernelUnbooted(): void
    {
        $kernel = new Kernel([
            new RecordingModule(
                name: 'reentrant',
                onBoot: static function (ContainerInterface $container): void {
                    $resolvedKernel = $container->get(Kernel::class);
                    self::assertInstanceOf(Kernel::class, $resolvedKernel);
                    $resolvedKernel->boot();
                },
            ),
        ]);

        try {
            $kernel->boot();
            self::fail('Expected CoreException for recursive boot() call.');
        } catch (CoreException $e) {
            self::assertStringContainsString('recursive boot()', $e->getMessage());
            self::assertFalse($kernel->isBooted());
        }
    }

    public function testFailedBootLeavesKernelUnbooted(): void
    {
        $kernel = new Kernel([
            new RecordingModule(
                name: 'failing',
                onBoot: static function (): void {
                    throw new RuntimeException('boom');
                },
            ),
        ]);

        try {
            $kernel->boot();
            self::fail('Expected RuntimeException from failing module boot.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
            self::assertFalse($kernel->isBooted());
        }

        $this->expectException(CoreException::class);
        $kernel->container();
    }

    public function testBootCanBeRetriedAndSucceedsAfterTransientRegisterOrBootFailure(): void
    {
        $bootAttempts = 0;
        $kernelAfterBootFailure = new Kernel([
            new RecordingModule(
                name: 'flaky-boot',
                onRegister: static function (ContainerBuilderInterface $builder): void {
                    $builder->singleton('recovered.boot', static fn(): string => 'ok');
                },
                onBoot: static function () use (&$bootAttempts): void {
                    ++$bootAttempts;

                    if ($bootAttempts === 1) {
                        throw new RuntimeException('transient boot failure');
                    }
                },
            ),
        ]);

        try {
            $kernelAfterBootFailure->boot();
            self::fail('Expected RuntimeException on first boot() attempt.');
        } catch (RuntimeException $e) {
            self::assertSame('transient boot failure', $e->getMessage());
            self::assertFalse($kernelAfterBootFailure->isBooted());
        }

        $kernelAfterBootFailure->boot();
        self::assertTrue($kernelAfterBootFailure->isBooted());
        self::assertSame(2, $bootAttempts);
        self::assertSame('ok', $kernelAfterBootFailure->container()->get('recovered.boot'));

        $registerAttempts = 0;
        $kernelAfterRegisterFailure = new Kernel([
            new RecordingModule(
                name: 'flaky-register',
                onRegister: static function (ContainerBuilderInterface $builder) use (&$registerAttempts): void {
                    ++$registerAttempts;

                    if ($registerAttempts === 1) {
                        throw new RuntimeException('transient register failure');
                    }

                    $builder->singleton('recovered.register', static fn(): string => 'registered');
                },
            ),
        ]);

        try {
            $kernelAfterRegisterFailure->boot();
            self::fail('Expected RuntimeException on first register() attempt.');
        } catch (RuntimeException $e) {
            self::assertSame('transient register failure', $e->getMessage());
            self::assertFalse($kernelAfterRegisterFailure->isBooted());
        }

        $kernelAfterRegisterFailure->boot();
        self::assertTrue($kernelAfterRegisterFailure->isBooted());
        self::assertSame(2, $registerAttempts);
        self::assertSame('registered', $kernelAfterRegisterFailure->container()->get('recovered.register'));
    }

    public function testRegistersDefaultOperationPipelineServicesAndAutoDiscoversTaggedOperations(): void
    {
        $auditLogger = new InMemoryAuditLogger();

        $operation = new readonly class implements OperationInterface {
            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'demo.echo',
                    description: 'Echoes message',
                    inputSchema: [
                        'type' => 'object',
                        'required' => ['message'],
                        'properties' => ['message' => ['type' => 'string']],
                    ],
                    outputSchema: ['type' => 'object'],
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult(data: ['echo' => $input['message']]);
            }
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'demo',
                onRegister: static function (ContainerBuilderInterface $builder) use ($operation, $auditLogger): void {
                    $builder->singleton('op.demo.echo', static fn(): OperationInterface => $operation, [OperationRegistry::OPERATION_TAG]);
                    $builder->singleton(AuditLoggerInterface::class, static fn(): AuditLoggerInterface => $auditLogger);
                    $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                    $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
                },
            ),
        ]);

        $kernel->boot();
        $container = $kernel->container();

        self::assertInstanceOf(JsonSchemaValidator::class, $container->get(SchemaValidatorInterface::class));
        self::assertInstanceOf(InMemoryIdempotencyStore::class, $container->get(IdempotencyStoreInterface::class));
        self::assertInstanceOf(AllowAllPolicyEnforcer::class, $container->get(PolicyEnforcerInterface::class));
        self::assertSame($auditLogger, $container->get(AuditLoggerInterface::class));

        $registry = $container->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $registry);
        self::assertTrue($registry->has('demo.echo'));
        self::assertSame($operation, $registry->get('demo.echo'));

        $bus = $container->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $actor = new readonly class implements ActorInterface {
            public function id(): string
            {
                return 'user:1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return [];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };

        $result = $bus->execute(new OperationRequest(
            operation: 'demo.echo',
            input: ['message' => 'hello'],
            context: new ExecutionContext($actor, 'corr-kernel'),
        ));

        self::assertSame(['echo' => 'hello'], $result->data);
        self::assertCount(1, $auditLogger->all());
        self::assertSame('demo.echo', $auditLogger->last()?->operation);
    }

    public function testRegistersNullAuditLoggerByDefault(): void
    {
        $kernel = new Kernel();
        $kernel->boot();

        self::assertInstanceOf(NullAuditLogger::class, $kernel->container()->get(AuditLoggerInterface::class));
    }

    public function testLeavesPolicyEnforcerUnboundAndFailsClosedWhenResolvingOperationBus(): void
    {
        $kernel = new Kernel();
        $kernel->boot();

        $container = $kernel->container();
        self::assertFalse($container->has(PolicyEnforcerInterface::class));

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage(PolicyEnforcerInterface::class);

        $container->get(OperationBus::class);
    }

    public function testRejectsInvalidServiceTaggedAsOperation(): void
    {
        $kernel = new Kernel([
            new RecordingModule(
                name: 'bad-op',
                onRegister: static function (ContainerBuilderInterface $builder): void {
                    $builder->singleton('op.invalid', static fn(): stdClass => new stdClass(), [OperationRegistry::OPERATION_TAG]);
                },
            ),
        ]);

        $kernel->boot();

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Service tagged "phrame.operation" must be an instance of');

        $kernel->container()->get(OperationRegistry::class);
    }

    public function testRegistersEventBusSingletonsWithZeroModules(): void
    {
        $kernel = new Kernel();
        $kernel->boot();

        $container = $kernel->container();

        self::assertTrue($container->has(ListenerProvider::class));
        self::assertTrue($container->has(ListenerProviderInterface::class));
        self::assertTrue($container->has(EventDispatcher::class));
        self::assertTrue($container->has(EventDispatcherInterface::class));

        $provider = $container->get(ListenerProviderInterface::class);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        self::assertInstanceOf(ListenerProvider::class, $provider);
        self::assertSame($provider, $container->get(ListenerProvider::class));
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        self::assertSame($dispatcher, $container->get(EventDispatcher::class));

        $event = new ConcreteEvent('noop');
        self::assertSame($event, $dispatcher->dispatch($event));
    }

    public function testAutoDiscoversTaggedEventSubscribersWithPriorityAndFifoOrdering(): void
    {
        /** @var list<string> $trace */
        $trace = [];
        $record = static function (string $entry) use (&$trace): void {
            $trace[] = $entry;
        };

        $subscriberA = new class ($record) implements EventSubscriberInterface {
            /**
             * @param Closure(string): void $record
             */
            public function __construct(private Closure $record) {}

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(ConcreteEvent::class, 'onDefaultFirst'),
                    new EventSubscription(ConcreteEvent::class, 'onHigh', 100),
                ];
            }

            public function onDefaultFirst(ConcreteEvent $event): void
            {
                ($this->record)('A:default:' . $event->name);
            }

            public function onHigh(ConcreteEvent $event): void
            {
                ($this->record)('A:high:' . $event->name);
            }
        };

        $subscriberB = new class ($record) implements EventSubscriberInterface {
            /**
             * @param Closure(string): void $record
             */
            public function __construct(private Closure $record) {}

            public function subscriptions(): array
            {
                return [
                    new EventSubscription(ConcreteEvent::class, 'onLow', -10),
                    new EventSubscription(ConcreteEvent::class, 'onDefaultSecond', 0),
                ];
            }

            public function onLow(ConcreteEvent $event): void
            {
                ($this->record)('B:low:' . $event->name);
            }

            public function onDefaultSecond(ConcreteEvent $event): void
            {
                ($this->record)('B:default:' . $event->name);
            }
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'sub-a',
                onRegister: static function (ContainerBuilderInterface $builder) use ($subscriberA): void {
                    $builder->singleton('sub.a', static fn(): EventSubscriberInterface => $subscriberA, [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
            new RecordingModule(
                name: 'sub-b',
                dependencies: ['sub-a'],
                onRegister: static function (ContainerBuilderInterface $builder) use ($subscriberB): void {
                    $builder->singleton('sub.b', static fn(): EventSubscriberInterface => $subscriberB, [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
        ]);

        $kernel->boot();
        // Idempotent second boot must not re-register listeners or replace singletons.
        $dispatcherFirst = $kernel->container()->get(EventDispatcherInterface::class);
        $providerFirst = $kernel->container()->get(ListenerProviderInterface::class);
        $kernel->boot();

        $dispatcher = $kernel->container()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        self::assertSame($dispatcherFirst, $dispatcher);
        self::assertSame($providerFirst, $kernel->container()->get(ListenerProviderInterface::class));

        $dispatcher->dispatch(new ConcreteEvent('fired'));

        self::assertSame(
            ['A:high:fired', 'A:default:fired', 'B:default:fired', 'B:low:fired'],
            $trace,
        );
    }

    public function testTaggedEventSubscribersMutateAlterEventAndRespectStopPropagation(): void
    {
        $alterSubscriber = new class implements EventSubscriberInterface {
            public function subscriptions(): array
            {
                return [
                    new EventSubscription(SchemaAlterEvent::class, 'addTitle', 50),
                    new EventSubscription(SchemaAlterEvent::class, 'addSlugAndStop', 20),
                    new EventSubscription(SchemaAlterEvent::class, 'shouldNotRun', 10),
                ];
            }

            public function addTitle(SchemaAlterEvent $event): void
            {
                $event->fields['title'] = ['type' => 'string'];
                $event->trace[] = 'title';
            }

            public function addSlugAndStop(SchemaAlterEvent $event): void
            {
                $event->fields['slug'] = ['type' => 'string'];
                $event->trace[] = 'slug-stop';
                $event->stopPropagation();
            }

            public function shouldNotRun(SchemaAlterEvent $event): void
            {
                $event->fields['ignored'] = ['type' => 'boolean'];
                $event->trace[] = 'ignored';
            }
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'alter-module',
                onRegister: static function (ContainerBuilderInterface $builder) use ($alterSubscriber): void {
                    $builder->singleton('sub.alter', static fn(): EventSubscriberInterface => $alterSubscriber, [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
        ]);

        $kernel->boot();
        $dispatcher = $kernel->container()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $event = new SchemaAlterEvent('article');
        $result = $dispatcher->dispatch($event);

        self::assertSame($event, $result);
        self::assertTrue($result->isPropagationStopped());
        self::assertSame(['title', 'slug-stop'], $result->trace);
        self::assertSame(
            [
                'title' => ['type' => 'string'],
                'slug' => ['type' => 'string'],
            ],
            $result->fields,
        );
    }

    public function testRejectsInvalidServiceTaggedAsEventSubscriber(): void
    {
        $kernel = new Kernel([
            new RecordingModule(
                name: 'bad-subscriber',
                onRegister: static function (ContainerBuilderInterface $builder): void {
                    $builder->singleton('sub.invalid', static fn(): stdClass => new stdClass(), [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
        ]);

        $kernel->boot();

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Service tagged "phrame.event_subscriber" must be an instance of');

        $kernel->container()->get(ListenerProviderInterface::class);
    }

    public function testRejectsInvalidSubscriptionEntryReturnedBySubscriber(): void
    {
        $badSubscriber = new class implements EventSubscriberInterface {
            /**
             * @return list<EventSubscription>
             */
            public function subscriptions(): array
            {
                /** @phpstan-ignore return.type */
                return ['not-an-event-subscription'];
            }
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'bad-subscription-entry',
                onRegister: static function (ContainerBuilderInterface $builder) use ($badSubscriber): void {
                    $builder->singleton('sub.bad-entry', static fn(): EventSubscriberInterface => $badSubscriber, [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
        ]);

        $kernel->boot();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('returned invalid subscription of type string; expected ' . EventSubscription::class);

        $kernel->container()->get(ListenerProviderInterface::class);
    }

    public function testRejectsSubscriberWithMissingMethod(): void
    {
        $missingMethodSubscriber = new class implements EventSubscriberInterface {
            public function subscriptions(): array
            {
                return [new EventSubscription(ConcreteEvent::class, 'doesNotExist')];
            }
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'missing-method',
                onRegister: static function (ContainerBuilderInterface $builder) use ($missingMethodSubscriber): void {
                    $builder->singleton('sub.missing', static fn(): EventSubscriberInterface => $missingMethodSubscriber, [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
        ]);

        $kernel->boot();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('does not define a public callable method "doesNotExist" for event "' . ConcreteEvent::class . '"');

        $kernel->container()->get(ListenerProviderInterface::class);
    }

    public function testRejectsSubscriberWithOnlyMagicCallMethod(): void
    {
        $magicSubscriber = new class implements EventSubscriberInterface {
            public function subscriptions(): array
            {
                return [new EventSubscription(ConcreteEvent::class, 'virtualHandler')];
            }

            /**
             * @param list<mixed> $arguments
             */
            public function __call(string $name, array $arguments): void {}
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'magic-method',
                onRegister: static function (ContainerBuilderInterface $builder) use ($magicSubscriber): void {
                    $builder->singleton('sub.magic', static fn(): EventSubscriberInterface => $magicSubscriber, [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
        ]);

        $kernel->boot();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('does not define a public callable method "virtualHandler"');

        $kernel->container()->get(ListenerProviderInterface::class);
    }

    public function testRejectsSubscriberWithNonPublicMethod(): void
    {
        $privateMethodSubscriber = new class implements EventSubscriberInterface {
            public function subscriptions(): array
            {
                return [new EventSubscription(ConcreteEvent::class, 'onSecret')];
            }

            /** @phpstan-ignore method.unused */
            private function onSecret(ConcreteEvent $event): void {}
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'private-method',
                onRegister: static function (ContainerBuilderInterface $builder) use ($privateMethodSubscriber): void {
                    $builder->singleton('sub.private', static fn(): EventSubscriberInterface => $privateMethodSubscriber, [EventSubscriberInterface::SERVICE_TAG]);
                },
            ),
        ]);

        $kernel->boot();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('does not define a public callable method "onSecret"');

        $kernel->container()->get(ListenerProviderInterface::class);
    }

    public function testModuleCanOverrideDefaultListenerProviderAndEventDispatcher(): void
    {
        $customProvider = new class implements ListenerProviderInterface {
            public bool $called = false;

            /**
             * @return list<callable>
             */
            public function getListenersForEvent(object $event): array
            {
                $this->called = true;

                return [];
            }
        };

        $kernelWithCustomProvider = new Kernel([
            new RecordingModule(
                name: 'provider-override',
                onRegister: static function (ContainerBuilderInterface $builder) use ($customProvider): void {
                    $builder->singleton(ListenerProviderInterface::class, static fn(): ListenerProviderInterface => $customProvider);
                },
            ),
        ]);

        $kernelWithCustomProvider->boot();
        $dispatcher = $kernelWithCustomProvider->container()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);
        $dispatcher->dispatch(new ConcreteEvent('custom-provider'));
        self::assertTrue($customProvider->called);

        $customDispatcher = new class implements EventDispatcherInterface {
            public int $dispatched = 0;

            public function dispatch(object $event): object
            {
                ++$this->dispatched;

                return $event;
            }
        };

        $kernelWithCustomDispatcher = new Kernel([
            new RecordingModule(
                name: 'dispatcher-override',
                onRegister: static function (ContainerBuilderInterface $builder) use ($customDispatcher): void {
                    $builder->singleton(EventDispatcherInterface::class, static fn(): EventDispatcherInterface => $customDispatcher);
                },
            ),
        ]);

        $kernelWithCustomDispatcher->boot();
        $resolvedDispatcher = $kernelWithCustomDispatcher->container()->get(EventDispatcherInterface::class);
        self::assertSame($customDispatcher, $resolvedDispatcher);
        $resolvedDispatcher->dispatch(new ConcreteEvent('custom-dispatcher'));
        self::assertSame(1, $customDispatcher->dispatched);
    }

    public function testWrongTypeCoreServiceOverridesThrowContainerException(): void
    {
        $kernelBadPolicy = new Kernel([
            new RecordingModule(
                name: 'bad-policy',
                onRegister: static function (ContainerBuilderInterface $builder): void {
                    $builder->singleton(PolicyEnforcerInterface::class, static fn(): stdClass => new stdClass());
                },
            ),
        ]);
        $kernelBadPolicy->boot();

        try {
            $kernelBadPolicy->container()->get(OperationBus::class);
            self::fail('Expected ContainerException when PolicyEnforcerInterface is overridden with stdClass.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(CoreException::class, $e);
            self::assertStringContainsString(PolicyEnforcerInterface::class, $e->getMessage());
            self::assertStringContainsString('stdClass', $e->getMessage());
        }

        $kernelBadClock = new Kernel([
            new RecordingModule(
                name: 'bad-clock',
                onRegister: static function (ContainerBuilderInterface $builder): void {
                    $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                    $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
                    $builder->singleton(ClockInterface::class, static fn(): stdClass => new stdClass());
                },
            ),
        ]);
        $kernelBadClock->boot();

        try {
            $kernelBadClock->container()->get(OperationBus::class);
            self::fail('Expected ContainerException when ClockInterface is overridden with stdClass.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(CoreException::class, $e);
            self::assertStringContainsString(ClockInterface::class, $e->getMessage());
            self::assertStringContainsString('stdClass', $e->getMessage());
        }

        $kernelBadListenerProvider = new Kernel([
            new RecordingModule(
                name: 'bad-provider',
                onRegister: static function (ContainerBuilderInterface $builder): void {
                    $builder->singleton(ListenerProviderInterface::class, static fn(): stdClass => new stdClass());
                },
            ),
        ]);
        $kernelBadListenerProvider->boot();

        try {
            $kernelBadListenerProvider->container()->get(EventDispatcherInterface::class);
            self::fail('Expected ContainerException when ListenerProviderInterface is overridden with stdClass.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(CoreException::class, $e);
            self::assertStringContainsString(ListenerProviderInterface::class, $e->getMessage());
            self::assertStringContainsString('stdClass', $e->getMessage());
        }
    }

    public function testRegistersDefaultLoggingServicesAndAllowsModuleOverrideOfLoggerChannelFactory(): void
    {
        $defaultKernel = new Kernel();
        $defaultKernel->boot();
        $defaultContainer = $defaultKernel->container();

        self::assertInstanceOf(AmbientLogContextStore::class, $defaultContainer->get(LogContextStoreInterface::class));
        self::assertInstanceOf(NullLoggerChannelFactory::class, $defaultContainer->get(LoggerChannelFactoryInterface::class));
        self::assertInstanceOf(NullLogger::class, $defaultContainer->get(LoggerInterface::class));

        $appLogger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $coreLogger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $customFactory = new readonly class ($appLogger, $coreLogger) implements LoggerChannelFactoryInterface {
            public function __construct(
                private LoggerInterface $appLogger,
                private LoggerInterface $coreLogger,
            ) {}

            public function channel(string $channel): LoggerInterface
            {
                return match ($channel) {
                    'app' => $this->appLogger,
                    'core' => $this->coreLogger,
                    default => new NullLogger(),
                };
            }
        };

        $logContextStore = new AmbientLogContextStore();

        $failingOp = new class ($logContextStore) implements OperationInterface {
            /** @var array<string, string|int|float|bool>|null */
            public ?array $capturedAmbientContext = null;

            public function __construct(
                private readonly LogContextStoreInterface $logContextStore,
            ) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'demo.fail',
                    description: 'Always fails',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $this->capturedAmbientContext = $this->logContextStore->all();

                throw new RuntimeException('boom-from-kernel');
            }
        };

        $kernel = new Kernel([
            new RecordingModule(
                name: 'custom-logging',
                onRegister: static function (ContainerBuilderInterface $builder) use ($customFactory, $logContextStore, $failingOp): void {
                    $builder->singleton(LoggerChannelFactoryInterface::class, static fn(): LoggerChannelFactoryInterface => $customFactory);
                    $builder->singleton(LogContextStoreInterface::class, static fn(): LogContextStoreInterface => $logContextStore);
                    $builder->singleton(AllowAllPolicyEnforcer::class, AllowAllPolicyEnforcer::class);
                    $builder->alias(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);
                    $builder->singleton('op.demo.fail', static fn(): OperationInterface => $failingOp, [OperationRegistry::OPERATION_TAG]);
                },
            ),
        ]);
        $kernel->boot();
        $container = $kernel->container();

        self::assertSame($customFactory, $container->get(LoggerChannelFactoryInterface::class));
        self::assertSame($appLogger, $container->get(LoggerInterface::class));
        self::assertSame($logContextStore, $container->get(LogContextStoreInterface::class));

        $bus = $container->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus);

        $actor = new readonly class implements ActorInterface {
            public function id(): string
            {
                return 'user:1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return [];
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };

        try {
            $bus->execute(new OperationRequest(
                operation: 'demo.fail',
                input: [],
                context: new ExecutionContext(actor: $actor, correlationId: 'corr-kernel-log'),
            ));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
            // Expected
        }

        self::assertCount(1, $coreLogger->records);
        self::assertSame('error', $coreLogger->records[0]['level']);
        self::assertSame('demo.fail', $coreLogger->records[0]['context']['operation'] ?? null);
        self::assertSame([
            'correlation_id' => 'corr-kernel-log',
            'operation' => 'demo.fail',
            'actor_id' => 'user:1',
            'actor_type' => 'human',
        ], $failingOp->capturedAmbientContext);
        self::assertSame([], $logContextStore->all());
    }

    /**
     * @param list<string> $dependencies
     * @param list<string> $events
     */
    private function createLifecycleModule(string $name, array $dependencies, array &$events): RecordingModule
    {
        return new RecordingModule(
            name: $name,
            dependencies: $dependencies,
            onRegister: static function (ContainerBuilderInterface $builder) use ($name, &$events): void {
                $events[] = 'register:' . $name;
                $builder->singleton('service.' . $name, static fn(): string => 'value:' . $name, ['module.service']);
            },
            onBoot: static function (ContainerInterface $container) use ($name, &$events): void {
                // All modules must already have registered their services before any boot() runs.
                self::assertTrue($container->has('service.D'));
                $events[] = 'boot:' . $name;
            },
        );
    }
}
