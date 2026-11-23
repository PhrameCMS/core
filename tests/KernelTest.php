<?php

declare(strict_types=1);

namespace Phrame\Core\Tests;

use DateTimeImmutable;
use Phrame\Core\Clock\SystemClock;
use Phrame\Core\Contract\ClockInterface;
use Phrame\Core\Contract\ContainerBuilderInterface;
use Phrame\Core\Contract\ModuleInterface;
use Phrame\Core\Contract\TaggedContainerInterface;
use Phrame\Core\Exception\CircularDependencyException;
use Phrame\Core\Exception\CoreException;
use Phrame\Core\Exception\MissingDependencyException;
use Phrame\Core\Kernel;
use Phrame\Core\Tests\Module\Fixture\RecordingModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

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
