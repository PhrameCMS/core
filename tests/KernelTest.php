<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests;

use DateTimeImmutable;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\MissingDependencyException;
use PhrameCms\Core\Kernel;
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
use PhrameCms\Core\Tests\Module\Fixture\RecordingModule;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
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

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Service tagged "phrame.operation" must implement');

        $kernel->container()->get(OperationRegistry::class);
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
