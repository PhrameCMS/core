<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container;

use ArgumentCountError;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Container\Container;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Exception\NotFoundException;
use PhrameCms\Core\Tests\Container\Fixture\AbstractService;
use PhrameCms\Core\Tests\Container\Fixture\AutowiredConsumer;
use PhrameCms\Core\Tests\Container\Fixture\ContainerExceptionThrowingService;
use PhrameCms\Core\Tests\Container\Fixture\CycleAlpha;
use PhrameCms\Core\Tests\Container\Fixture\CycleBeta;
use PhrameCms\Core\Tests\Container\Fixture\IntersectionRequiredService;
use PhrameCms\Core\Tests\Container\Fixture\NoConstructorService;
use PhrameCms\Core\Tests\Container\Fixture\NullableNoDefaultConsumer;
use PhrameCms\Core\Tests\Container\Fixture\PrivateConstructorService;
use PhrameCms\Core\Tests\Container\Fixture\RequiredArgService;
use PhrameCms\Core\Tests\Container\Fixture\SampleService;
use PhrameCms\Core\Tests\Container\Fixture\StaticFactory;
use PhrameCms\Core\Tests\Container\Fixture\ThrowingConstructorService;
use PhrameCms\Core\Tests\Container\Fixture\UnionRequiredService;
use PhrameCms\Core\Tests\Container\Fixture\UntypedRequiredService;
use PhrameCms\Core\Tests\Container\Fixture\VariadicBuiltinService;
use PhrameCms\Core\Tests\Container\Fixture\VariadicNullableService;
use PhrameCms\Core\Tests\Container\Fixture\VariadicRegisteredClassService;
use PhrameCms\Core\Tests\Container\Fixture\VariadicUnregisteredClassService;
use PhrameCms\Core\Tests\Container\Fixture\ZeroArgThrowingService;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;
use stdClass;

final class ContainerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SampleService::$instancesCreated = 0;
    }

    public function testBuilderAndContainerImplementContracts(): void
    {
        $builder = new ContainerBuilder();
        $container = $builder->build();

        self::assertInstanceOf(ContainerBuilderInterface::class, $builder);
        self::assertInstanceOf(Container::class, $container);
        self::assertInstanceOf(TaggedContainerInterface::class, $container);
        self::assertInstanceOf(ContainerInterface::class, $container);
    }

    public function testSingletonCachingVersusFactoryReInstantiation(): void
    {
        $singletonCalls = 0;
        $factoryCalls = 0;

        $builder = new ContainerBuilder();
        $builder->singleton('singleton.closure', static function () use (&$singletonCalls): stdClass {
            ++$singletonCalls;

            return new stdClass();
        });
        $builder->factory('factory.closure', static function () use (&$factoryCalls): stdClass {
            ++$factoryCalls;

            return new stdClass();
        });
        $builder->singleton('singleton.class', SampleService::class);
        $builder->factory('factory.class', SampleService::class);

        $container = $builder->build();

        self::assertTrue($container->has('singleton.closure'));
        self::assertTrue($container->has('factory.closure'));
        self::assertTrue($container->has('singleton.class'));
        self::assertTrue($container->has('factory.class'));

        $s1 = $container->get('singleton.closure');
        $s2 = $container->get('singleton.closure');
        self::assertSame($s1, $s2);
        self::assertSame(1, $singletonCalls);

        $f1 = $container->get('factory.closure');
        $f2 = $container->get('factory.closure');
        self::assertNotSame($f1, $f2);
        self::assertSame(2, $factoryCalls);

        $sc1 = $container->get('singleton.class');
        $sc2 = $container->get('singleton.class');
        self::assertInstanceOf(SampleService::class, $sc1);
        self::assertSame($sc1, $sc2);

        $fc1 = $container->get('factory.class');
        $fc2 = $container->get('factory.class');
        self::assertInstanceOf(SampleService::class, $fc1);
        self::assertInstanceOf(SampleService::class, $fc2);
        self::assertNotSame($fc1, $fc2);
        self::assertSame(3, SampleService::$instancesCreated);
    }

    public function testSingletonCachesNullReturnValue(): void
    {
        $calls = 0;

        $builder = new ContainerBuilder();
        $builder->singleton('nullable', static function () use (&$calls): null {
            ++$calls;

            return null;
        });

        $container = $builder->build();

        self::assertNull($container->get('nullable'));
        self::assertNull($container->get('nullable'));
        self::assertSame(1, $calls);
    }

    public function testCallableStringAndInvokableObjectFactoriesReceiveContainer(): void
    {
        $invokable = new class {
            public function __invoke(ContainerInterface $container): string
            {
                return $container->has('sample') ? 'found' : 'missing';
            }
        };

        $builder = new ContainerBuilder();
        $builder->singleton('sample', SampleService::class);
        $builder->factory('static.callable', StaticFactory::class . '::create');
        $builder->singleton('invokable.factory', $invokable);

        $container = $builder->build();

        $staticResult = $container->get('static.callable');
        self::assertInstanceOf(stdClass::class, $staticResult);
        self::assertTrue($staticResult->hasSample);
        self::assertSame('found', $container->get('invokable.factory'));
    }

    public function testMissingServiceThrowsPsr11NotFoundException(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('needs.missing', static fn(ContainerInterface $c): mixed => $c->get('missing.dependency'));
        $container = $builder->build();

        self::assertFalse($container->has('missing.service'));

        try {
            $container->get('missing.service');
            self::fail('Expected NotFoundException to be thrown.');
        } catch (NotFoundException $e) {
            self::assertInstanceOf(NotFoundExceptionInterface::class, $e);
            self::assertSame('missing.service', $e->serviceId());
        }

        try {
            $container->get('needs.missing');
            self::fail('Expected nested NotFoundException to propagate unwrapped.');
        } catch (NotFoundException $e) {
            self::assertInstanceOf(NotFoundExceptionInterface::class, $e);
            self::assertSame('missing.dependency', $e->serviceId());
        }
    }

    public function testDanglingAliasReturnsFalseForHasAndThrowsNotFoundOnGet(): void
    {
        $builder = new ContainerBuilder();
        $builder->alias('orphan.alias', 'missing.target');

        $container = $builder->build();

        self::assertFalse($container->has('orphan.alias'));

        try {
            $container->get('orphan.alias');
            self::fail('Expected NotFoundException for dangling alias.');
        } catch (NotFoundException $e) {
            self::assertInstanceOf(NotFoundExceptionInterface::class, $e);
            self::assertSame('missing.target', $e->serviceId());
        }
    }

    public function testAliasesAndChainedAliasesResolveTransparently(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('primary.singleton', static fn(): stdClass => new stdClass());
        $builder->alias('alias.one', 'primary.singleton');
        $builder->alias('alias.two', 'alias.one');
        $builder->alias('alias.three', 'alias.two');

        $builder->factory('primary.factory', static fn(): stdClass => new stdClass());
        $builder->alias('factory.alias', 'primary.factory');

        $container = $builder->build();

        self::assertTrue($container->has('alias.one'));
        self::assertTrue($container->has('alias.two'));
        self::assertTrue($container->has('alias.three'));
        self::assertTrue($container->has('factory.alias'));

        $instance = $container->get('primary.singleton');
        self::assertSame($instance, $container->get('alias.one'));
        self::assertSame($instance, $container->get('alias.two'));
        self::assertSame($instance, $container->get('alias.three'));

        self::assertNotSame($container->get('factory.alias'), $container->get('factory.alias'));
    }

    public function testDirectAndChainedCircularAliasDetection(): void
    {
        $builder = new ContainerBuilder();
        $builder->alias('self.loop', 'self.loop');
        $builder->alias('entry', 'a');
        $builder->alias('a', 'b');
        $builder->alias('b', 'c');
        $builder->alias('c', 'a');

        $container = $builder->build();

        self::assertFalse($container->has('self.loop'));
        self::assertFalse($container->has('entry'));
        self::assertFalse($container->has('a'));

        try {
            $container->get('self.loop');
            self::fail('Expected CircularDependencyException for self alias.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['self.loop', 'self.loop'], $e->cycle());
        }

        try {
            $container->get('entry');
            self::fail('Expected CircularDependencyException for chained circular alias.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['a', 'b', 'c', 'a'], $e->cycle());
        }
    }

    public function testCircularServiceAndMixedAliasServiceDetection(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('self.service', static fn(ContainerInterface $c): mixed => $c->get('self.service'));

        $builder->singleton('entry.service', static fn(ContainerInterface $c): mixed => $c->get('svc.a'));
        $builder->singleton('svc.a', static fn(ContainerInterface $c): mixed => $c->get('svc.b'));
        $builder->singleton('svc.b', static fn(ContainerInterface $c): mixed => $c->get('svc.a'));

        $builder->singleton('mixed.a', static fn(ContainerInterface $c): mixed => $c->get('mixed.b.alias'));
        $builder->alias('mixed.b.alias', 'mixed.b');
        $builder->singleton('mixed.b', static fn(ContainerInterface $c): mixed => $c->get('mixed.a.alias'));
        $builder->alias('mixed.a.alias', 'mixed.a');

        $container = $builder->build();

        try {
            $container->get('self.service');
            self::fail('Expected CircularDependencyException for self-referencing service.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['self.service', 'self.service'], $e->cycle());
        }

        try {
            $container->get('entry.service');
            self::fail('Expected CircularDependencyException for indirect service cycle.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['svc.a', 'svc.b', 'svc.a'], $e->cycle());
        }

        try {
            $container->get('mixed.a');
            self::fail('Expected CircularDependencyException for mixed alias/service cycle.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['mixed.a', 'mixed.b', 'mixed.a'], $e->cycle());
        }
    }

    public function testDiamondDependenciesAndSequentialFactoryCallsAreNotCircular(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('shared', static fn(): stdClass => new stdClass());
        $builder->singleton('left', static fn(ContainerInterface $c): mixed => $c->get('shared'));
        $builder->singleton('right', static fn(ContainerInterface $c): mixed => $c->get('shared'));
        $builder->singleton('diamond', static fn(ContainerInterface $c): array => [
            'left' => $c->get('left'),
            'right' => $c->get('right'),
        ]);

        $builder->factory('token', static fn(): stdClass => new stdClass());
        $builder->singleton('pair', static fn(ContainerInterface $c): array => [
            $c->get('token'),
            $c->get('token'),
        ]);

        $container = $builder->build();

        /** @var array{left: stdClass, right: stdClass} $diamond */
        $diamond = $container->get('diamond');
        self::assertSame($diamond['left'], $diamond['right']);

        /** @var list<stdClass> $pair */
        $pair = $container->get('pair');
        self::assertCount(2, $pair);
        self::assertNotSame($pair[0], $pair[1]);
    }

    public function testResolutionStackRecoversAfterFactoryException(): void
    {
        $attempts = 0;

        $builder = new ContainerBuilder();
        $builder->factory('flaky', static function () use (&$attempts): string {
            ++$attempts;

            if ($attempts === 1) {
                throw new RuntimeException('transient failure');
            }

            return 'recovered';
        });

        $container = $builder->build();

        try {
            $container->get('flaky');
            self::fail('Expected ContainerException on first attempt.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(ContainerExceptionInterface::class, $e);
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertSame('transient failure', $e->getPrevious()->getMessage());
        }

        self::assertSame('recovered', $container->get('flaky'));
    }

    public function testTaggedServicePriorityOrderingAndEmptyTagBehavior(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('low', static fn(): string => 'low');
        $builder->singleton('default.first', static fn(): string => 'default.first', ['handler']);
        $builder->singleton('default.second', static fn(): string => 'default.second', ['handler']);
        $builder->singleton('high.first', static fn(): string => 'high.first');
        $builder->singleton('high.second', static fn(): string => 'high.second');
        $builder->singleton('highest', static fn(): string => 'highest');

        $builder->tag('low', 'handler', -10);
        $builder->tag('high.first', 'handler', 50);
        $builder->tag('high.second', 'handler', 50);
        $builder->tag('highest', 'handler', 100);

        $container = $builder->build();

        self::assertSame([], $container->tagged('unknown.tag'));
        self::assertSame(
            ['highest', 'high.first', 'high.second', 'default.first', 'default.second', 'low'],
            $container->tagged('handler'),
        );
    }

    public function testMultipleTagsOnSameServiceAndRetaggingPriorityUpdate(): void
    {
        $builder = new ContainerBuilder();
        // Tagging before registration should still resolve once service is registered.
        $builder->tag('multi', 'tag.c', 20);
        $builder->singleton('multi', static fn(): stdClass => new stdClass(), ['tag.a', 'tag.b']);
        $builder->singleton('other', static fn(): stdClass => new stdClass(), ['tag.a', 'tag.c']);

        // Re-tagging 'multi' on 'tag.a' should update priority without creating duplicates.
        $builder->tag('multi', 'tag.a', 10);

        $container = $builder->build();

        $multi = $container->get('multi');
        $other = $container->get('other');

        self::assertSame([$multi, $other], $container->tagged('tag.a'));
        self::assertSame([$multi], $container->tagged('tag.b'));
        self::assertSame([$multi, $other], $container->tagged('tag.c'));
    }

    public function testTaggedFactoriesAndAliases(): void
    {
        $builder = new ContainerBuilder();
        $builder->factory('worker', static fn(): stdClass => new stdClass(), ['workers']);
        $builder->singleton('shared.impl', static fn(): stdClass => new stdClass());
        $builder->alias('shared.alias', 'shared.impl');
        $builder->tag('shared.alias', 'aliased.tag', 5);

        $container = $builder->build();

        $firstRun = $container->tagged('workers');
        $secondRun = $container->tagged('workers');
        self::assertCount(1, $firstRun);
        self::assertCount(1, $secondRun);
        self::assertNotSame($firstRun[0], $secondRun[0]);

        $aliased = $container->tagged('aliased.tag');
        self::assertSame([$container->get('shared.impl')], $aliased);
    }

    public function testTaggedMissingServiceThrowsNotFoundException(): void
    {
        $builder = new ContainerBuilder();
        $builder->tag('ghost.service', 'broken.tag');

        $container = $builder->build();

        $this->expectException(NotFoundException::class);
        $container->tagged('broken.tag');
    }

    public function testBuilderIsolationAndDefinitionAliasOverrides(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('svc', static fn(): stdClass => new stdClass());

        $containerA = $builder->build();
        $containerB = $builder->build();

        self::assertNotSame($containerA->get('svc'), $containerB->get('svc'));

        // Overriding svc with an alias on the builder must not mutate previously built containers.
        $builder->singleton('replacement', static fn(): string => 'v2');
        $builder->alias('svc', 'replacement');

        $containerC = $builder->build();

        self::assertInstanceOf(stdClass::class, $containerA->get('svc'));
        self::assertSame('v2', $containerC->get('svc'));

        // Overriding an alias back to a concrete definition.
        $builder->singleton('svc', static fn(): string => 'v3');
        $containerD = $builder->build();
        self::assertSame('v3', $containerD->get('svc'));
    }

    public function testInvalidClassStringDefinitionsThrowContainerException(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('unknown.class', 'PhrameCms\\Core\\Tests\\Container\\NonExistentClass');
        $builder->singleton('abstract.class', AbstractService::class);
        $builder->singleton('required.arg', RequiredArgService::class);

        $container = $builder->build();

        try {
            $container->get('unknown.class');
            self::fail('Expected ContainerException for "unknown.class".');
        } catch (ContainerException $e) {
            self::assertInstanceOf(ContainerExceptionInterface::class, $e);
            self::assertStringContainsString('references unknown class', $e->getMessage());
            self::assertStringContainsString('NonExistentClass', $e->getMessage());
        }

        foreach (['abstract.class', 'required.arg'] as $id) {
            try {
                $container->get($id);
                self::fail(sprintf('Expected ContainerException for "%s".', $id));
            } catch (ContainerException $e) {
                self::assertInstanceOf(ContainerExceptionInterface::class, $e);
                self::assertStringContainsString('Failed to instantiate service', $e->getMessage());
            }
        }
    }

    public function testSingletonAndFactoryClassStringsDoNotImplicitlyAutowireDependencies(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton(SystemClock::class, SystemClock::class);
        $builder->alias(ClockInterface::class, SystemClock::class);
        $builder->singleton(SampleService::class, SampleService::class);
        $builder->singleton(NoConstructorService::class, NoConstructorService::class);
        $builder->singleton('direct.singleton', AutowiredConsumer::class);
        $builder->factory('direct.factory', AutowiredConsumer::class);

        $container = $builder->build();

        foreach (['direct.singleton', 'direct.factory'] as $id) {
            try {
                $container->get($id);
                self::fail(sprintf('Expected ContainerException because "%s" must not implicitly autowire.', $id));
            } catch (ContainerException $e) {
                self::assertStringContainsString('Failed to instantiate service "' . $id . '"', $e->getMessage());
                self::assertInstanceOf(ArgumentCountError::class, $e->getPrevious());
            }
        }
    }

    public function testDirectAndAutowiredConstructorExceptionWrappingAndContainerExceptionPassThrough(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton(SampleService::class, SampleService::class);
        $builder->singleton('direct.throwing', ZeroArgThrowingService::class);
        $builder->singleton('direct.container.exception', ContainerExceptionThrowingService::class);
        $builder->autowire(ContainerExceptionThrowingService::class);

        $container = $builder->build();

        try {
            $container->get('direct.throwing');
            self::fail('Expected ContainerException wrapping direct constructor RuntimeException.');
        } catch (ContainerException $e) {
            self::assertStringContainsString('Failed to instantiate service "direct.throwing"', $e->getMessage());
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertSame('direct constructor exploded', $e->getPrevious()->getMessage());
        }

        try {
            $container->get('direct.container.exception');
            self::fail('Expected NotFoundException to propagate unwrapped from direct constructor.');
        } catch (NotFoundException $e) {
            self::assertSame('ctor.missing', $e->serviceId());
        }

        try {
            $container->get(ContainerExceptionThrowingService::class);
            self::fail('Expected NotFoundException to propagate unwrapped from autowired constructor.');
        } catch (NotFoundException $e) {
            self::assertSame('ctor.missing', $e->serviceId());
        }
    }

    public function testNumericStringServiceAndAliasIdsInTagsAndCycles(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('10', static fn(): string => 'ten', ['numeric']);
        $builder->singleton('20', static fn(): string => 'twenty');
        $builder->tag('20', 'numeric', 5);

        $builder->alias('100', '200');
        $builder->alias('200', '100');

        $builder->singleton('svc.alpha', static fn(ContainerInterface $c): mixed => $c->get('300'));
        $builder->singleton('300', static fn(ContainerInterface $c): mixed => $c->get('svc.alpha'));

        $container = $builder->build();

        self::assertSame(['twenty', 'ten'], $container->tagged('numeric'));
        self::assertFalse($container->has('100'));

        try {
            $container->get('100');
            self::fail('Expected CircularDependencyException for numeric-string alias cycle.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['100', '200', '100'], $e->cycle());
        }

        try {
            $container->get('svc.alpha');
            self::fail('Expected CircularDependencyException for service cycle with numeric-string ID.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['svc.alpha', '300', 'svc.alpha'], $e->cycle());
        }
    }

    public function testGetTypedResolvesMatchingTypeAndAliasesWithoutCasts(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('sample', SampleService::class);
        $builder->singleton(SystemClock::class, SystemClock::class);
        $builder->alias(ClockInterface::class, SystemClock::class);

        $container = $builder->build();

        $sample = $container->getTyped('sample', SampleService::class);
        self::assertSame(1, $sample->sequence);

        $clock = $container->getTyped(ClockInterface::class, ClockInterface::class);
        self::assertInstanceOf(SystemClock::class, $clock);
        self::assertGreaterThan(0, $clock->now()->getTimestamp());
    }

    public function testGetTypedThrowsNotFoundAndContainerExceptionOnMismatch(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('wrong.object', static fn(): stdClass => new stdClass());
        $builder->singleton('scalar.value', static fn(): string => 'hello');
        $builder->singleton('null.value', static fn(): null => null);

        $container = $builder->build();

        try {
            $container->getTyped('missing.typed', SampleService::class);
            self::fail('Expected NotFoundException for missing typed service.');
        } catch (NotFoundException $e) {
            self::assertSame('missing.typed', $e->serviceId());
        }

        foreach ([
            'wrong.object' => 'stdClass',
            'scalar.value' => 'string',
            'null.value' => 'null',
        ] as $id => $expectedDebugType) {
            try {
                $container->getTyped($id, SampleService::class);
                self::fail(sprintf('Expected ContainerException for "%s".', $id));
            } catch (ContainerException $e) {
                self::assertStringContainsString($id, $e->getMessage());
                self::assertStringContainsString(SampleService::class, $e->getMessage());
                self::assertStringContainsString($expectedDebugType, $e->getMessage());
            }
        }
    }

    public function testTaggedAsReturnsTypedListInPriorityAndFifoOrder(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('s.low', SampleService::class);
        $builder->singleton('s.default1', SampleService::class, ['samples']);
        $builder->singleton('s.default2', SampleService::class, ['samples']);
        $builder->singleton('s.high', SampleService::class);

        $builder->tag('s.low', 'samples', -5);
        $builder->tag('s.high', 'samples', 20);

        $container = $builder->build();

        self::assertSame([], $container->taggedAs('nonexistent.tag', SampleService::class));

        $services = $container->taggedAs('samples', SampleService::class);
        self::assertCount(4, $services);
        // Resolution order follows descending priority (high, default1, default2, low).
        self::assertSame([1, 2, 3, 4], array_map(static fn(SampleService $s): int => $s->sequence, $services));
        self::assertSame($container->getTyped('s.high', SampleService::class), $services[0]);
        self::assertSame($container->getTyped('s.default1', SampleService::class), $services[1]);
        self::assertSame($container->getTyped('s.default2', SampleService::class), $services[2]);
        self::assertSame($container->getTyped('s.low', SampleService::class), $services[3]);
    }

    public function testTaggedAsThrowsContainerExceptionOnTypeMismatch(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('good', SampleService::class, ['mixed']);
        $builder->singleton('bad', static fn(): stdClass => new stdClass(), ['mixed']);

        $container = $builder->build();

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Service tagged "mixed" must be an instance of ' . SampleService::class . ', got stdClass.');

        $container->taggedAs('mixed', SampleService::class);
    }

    public function testAutowireZeroArgNoConstructorSharedNonSharedAndAliasOverride(): void
    {
        $builder = new ContainerBuilder();
        $builder->alias(NoConstructorService::class, 'stale.alias');
        $builder->autowire(NoConstructorService::class, ['no.ctor']);
        $builder->autowire(SampleService::class, ['samples'], shared: false);

        $container = $builder->build();

        $noCtor1 = $container->getTyped(NoConstructorService::class, NoConstructorService::class);
        $noCtor2 = $container->getTyped(NoConstructorService::class, NoConstructorService::class);
        self::assertSame($noCtor1, $noCtor2);
        self::assertSame('no-ctor', $noCtor1->tag);
        self::assertSame([$noCtor1], $container->taggedAs('no.ctor', NoConstructorService::class));

        $sample1 = $container->getTyped(SampleService::class, SampleService::class);
        $sample2 = $container->getTyped(SampleService::class, SampleService::class);
        self::assertNotSame($sample1, $sample2);
        self::assertSame(1, $sample1->sequence);
        self::assertSame(2, $sample2->sequence);

        $taggedSamples = $container->taggedAs('samples', SampleService::class);
        self::assertCount(1, $taggedSamples);
        self::assertSame(3, $taggedSamples[0]->sequence);
    }

    public function testAutowireResolvesDependenciesAliasesOptionalDefaultsAndNullables(): void
    {
        $builder = new ContainerBuilder();
        // Builtin scalar service IDs must never be resolved for scalar constructor params.
        $builder->singleton('string', static fn(): string => 'decoy-scalar');
        $builder->singleton(SystemClock::class, SystemClock::class);
        $builder->alias(ClockInterface::class, SystemClock::class);
        $builder->autowire(SampleService::class);
        $builder->autowire(NoConstructorService::class);
        $builder->autowire(AutowiredConsumer::class, ['consumers']);
        $builder->alias('consumer.alias', AutowiredConsumer::class);

        $container = $builder->build();

        $consumer = $container->getTyped(AutowiredConsumer::class, AutowiredConsumer::class);
        self::assertSame($consumer, $container->getTyped('consumer.alias', AutowiredConsumer::class));
        self::assertSame([$consumer], $container->taggedAs('consumers', AutowiredConsumer::class));
        self::assertSame($container->getTyped(ClockInterface::class, ClockInterface::class), $consumer->clock);
        self::assertSame($container->getTyped(SampleService::class, SampleService::class), $consumer->sample);
        self::assertSame($container->getTyped(NoConstructorService::class, NoConstructorService::class), $consumer->optionalService);
        self::assertNull($consumer->nullableUnregistered);
        self::assertSame('default-label', $consumer->label);
        self::assertNull($consumer->nullableScalar);
    }

    public function testAutowirePassesNullForNullableParametersWithoutDefaults(): void
    {
        $builder = new ContainerBuilder();
        $builder->autowire(NullableNoDefaultConsumer::class);

        $container = $builder->build();

        $consumer = $container->getTyped(NullableNoDefaultConsumer::class, NullableNoDefaultConsumer::class);
        self::assertNull($consumer->optionalService);
        self::assertNull($consumer->optionalLabel);
        self::assertNull($consumer->nullableUnion);
    }

    public function testAutowireOmitsArgumentsForVariadicParameters(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton(SystemClock::class, SystemClock::class);
        $builder->alias(ClockInterface::class, SystemClock::class);
        $builder->autowire(SampleService::class);
        $builder->autowire(VariadicBuiltinService::class);
        $builder->autowire(VariadicNullableService::class);
        $builder->autowire(VariadicUnregisteredClassService::class);
        $builder->autowire(VariadicRegisteredClassService::class);

        $container = $builder->build();

        $builtin = $container->getTyped(VariadicBuiltinService::class, VariadicBuiltinService::class);
        self::assertSame($container->getTyped(SampleService::class, SampleService::class), $builtin->sample);
        self::assertSame([], $builtin->tags);

        $nullable = $container->getTyped(VariadicNullableService::class, VariadicNullableService::class);
        self::assertSame([], $nullable->tags);

        $unregistered = $container->getTyped(
            VariadicUnregisteredClassService::class,
            VariadicUnregisteredClassService::class,
        );
        self::assertSame([], $unregistered->items);

        $registered = $container->getTyped(
            VariadicRegisteredClassService::class,
            VariadicRegisteredClassService::class,
        );
        self::assertSame($container->getTyped(ClockInterface::class, ClockInterface::class), $registered->clock);
        self::assertSame([], $registered->items);
    }

    public function testAutowireDetectsCircularDependencies(): void
    {
        $builder = new ContainerBuilder();
        $builder->autowire(CycleAlpha::class);
        $builder->autowire(CycleBeta::class);

        $container = $builder->build();

        try {
            $container->getTyped(CycleAlpha::class, CycleAlpha::class);
            self::fail('Expected CircularDependencyException for autowired cycle.');
        } catch (CircularDependencyException $e) {
            self::assertSame([CycleAlpha::class, CycleBeta::class, CycleAlpha::class], $e->cycle());
        }
    }

    public function testAutowireSurfacesCircularAliasesForRequiredDefaultAndNullableParameters(): void
    {
        // 1. Required parameter targeting a circular alias
        $requiredBuilder = new ContainerBuilder();
        $requiredBuilder->alias(ClockInterface::class, 'clock.loop');
        $requiredBuilder->alias('clock.loop', ClockInterface::class);
        $requiredBuilder->autowire(SampleService::class);
        $requiredBuilder->autowire(AutowiredConsumer::class);
        $requiredContainer = $requiredBuilder->build();

        self::assertFalse($requiredContainer->has(ClockInterface::class));

        try {
            $requiredContainer->getTyped(AutowiredConsumer::class, AutowiredConsumer::class);
            self::fail('Expected CircularDependencyException for required autowired parameter circular alias.');
        } catch (CircularDependencyException $e) {
            self::assertSame([ClockInterface::class, 'clock.loop', ClockInterface::class], $e->cycle());
        }

        // 2. Default-valued parameter targeting a circular alias
        $defaultBuilder = new ContainerBuilder();
        $defaultBuilder->singleton(SystemClock::class, SystemClock::class);
        $defaultBuilder->alias(ClockInterface::class, SystemClock::class);
        $defaultBuilder->autowire(SampleService::class);
        $defaultBuilder->alias(NoConstructorService::class, 'optional.loop');
        $defaultBuilder->alias('optional.loop', NoConstructorService::class);
        $defaultBuilder->autowire(AutowiredConsumer::class);
        $defaultContainer = $defaultBuilder->build();

        self::assertFalse($defaultContainer->has(NoConstructorService::class));

        try {
            $defaultContainer->getTyped(AutowiredConsumer::class, AutowiredConsumer::class);
            self::fail('Expected CircularDependencyException for default-valued autowired parameter circular alias.');
        } catch (CircularDependencyException $e) {
            self::assertSame([NoConstructorService::class, 'optional.loop', NoConstructorService::class], $e->cycle());
        }

        // 3. Nullable parameter (without default) targeting a circular alias
        $nullableBuilder = new ContainerBuilder();
        $nullableBuilder->alias(NoConstructorService::class, 'nullable.loop');
        $nullableBuilder->alias('nullable.loop', NoConstructorService::class);
        $nullableBuilder->autowire(NullableNoDefaultConsumer::class);
        $nullableContainer = $nullableBuilder->build();

        self::assertFalse($nullableContainer->has(NoConstructorService::class));

        try {
            $nullableContainer->getTyped(NullableNoDefaultConsumer::class, NullableNoDefaultConsumer::class);
            self::fail('Expected CircularDependencyException for nullable autowired parameter circular alias.');
        } catch (CircularDependencyException $e) {
            self::assertSame([NoConstructorService::class, 'nullable.loop', NoConstructorService::class], $e->cycle());
        }
    }

    public function testAutowireFailsClearlyForUnresolvableRequiredParameters(): void
    {
        $builder = new ContainerBuilder();
        $builder->autowire(AutowiredConsumer::class);
        $builder->autowire(RequiredArgService::class);
        $builder->autowire(UnionRequiredService::class);
        $builder->autowire(IntersectionRequiredService::class);
        $builder->autowire(UntypedRequiredService::class);

        $container = $builder->build();

        $cases = [
            [AutowiredConsumer::class, '$clock', ClockInterface::class],
            [RequiredArgService::class, '$name', 'string'],
            [UnionRequiredService::class, '$dependency', SampleService::class . '|' . NoConstructorService::class],
            [IntersectionRequiredService::class, '$dependency', 'Countable&Iterator'],
            [UntypedRequiredService::class, '$untyped', 'untyped'],
        ];

        foreach ($cases as [$class, $paramName, $expectedType]) {
            try {
                $container->get($class);
                self::fail(sprintf('Expected ContainerException for autowiring "%s".', $class));
            } catch (ContainerException $e) {
                self::assertStringContainsString($class, $e->getMessage());
                self::assertStringContainsString($paramName, $e->getMessage());
                self::assertStringContainsString($expectedType, $e->getMessage());
            }
        }
    }

    public function testAutowireRejectsUnknownAndNonInstantiableClassesAndInterfaces(): void
    {
        $builder = new ContainerBuilder();
        /** @phpstan-ignore argument.type */
        $builder->autowire('PhrameCms\\Core\\Tests\\Container\\UnknownAutowiredClass');
        $builder->autowire(ClockInterface::class);
        $builder->autowire(AbstractService::class);
        $builder->autowire(PrivateConstructorService::class);

        $container = $builder->build();

        try {
            $container->get('PhrameCms\\Core\\Tests\\Container\\UnknownAutowiredClass');
            self::fail('Expected ContainerException for unknown class.');
        } catch (ContainerException $e) {
            self::assertStringContainsString('Cannot autowire unknown class', $e->getMessage());
        }

        foreach ([ClockInterface::class, AbstractService::class, PrivateConstructorService::class] as $nonInstantiable) {
            try {
                $container->get($nonInstantiable);
                self::fail(sprintf('Expected ContainerException for non-instantiable "%s".', $nonInstantiable));
            } catch (ContainerException $e) {
                self::assertStringContainsString('Cannot autowire non-instantiable class or interface', $e->getMessage());
                self::assertStringContainsString($nonInstantiable, $e->getMessage());
            }
        }
    }

    public function testAutowireWrapsConstructorExceptionInContainerException(): void
    {
        $builder = new ContainerBuilder();
        $builder->autowire(SampleService::class);
        $builder->autowire(ThrowingConstructorService::class);

        $container = $builder->build();

        try {
            $container->getTyped(ThrowingConstructorService::class, ThrowingConstructorService::class);
            self::fail('Expected ContainerException when autowired constructor throws.');
        } catch (ContainerException $e) {
            self::assertStringContainsString('Failed to autowire service', $e->getMessage());
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertSame('constructor exploded', $e->getPrevious()->getMessage());
        }
    }

    public function testBindingPriorityPreventsLowerPriorityOverridesAcrossDefinitionsAndAliases(): void
    {
        $builder = new ContainerBuilder();

        // High-priority singleton registered BEFORE default-priority singleton & alias
        $builder->singleton(
            'svc.override',
            static fn(): string => 'override-value',
            ['winning.tag'],
            priority: ContainerBuilderInterface::PRIORITY_OVERRIDE,
        );
        $builder->singleton(
            'svc.override',
            static fn(): string => 'default-value',
            ['losing.tag'],
            priority: ContainerBuilderInterface::PRIORITY_DEFAULT,
        );
        $builder->alias('svc.override', 'other.target', priority: 50);

        // Equal priority remains last-write-wins
        $builder->singleton('svc.tie', static fn(): string => 'first', priority: 10);
        $builder->singleton('svc.tie', static fn(): string => 'second', priority: 10);

        // Alias registered at high priority cannot be clobbered by lower-priority alias or definition
        $builder->singleton('target.high', static fn(): string => 'high-target');
        $builder->singleton('target.low', static fn(): string => 'low-target');
        $builder->alias('svc.alias', 'target.high', priority: ContainerBuilderInterface::PRIORITY_OVERRIDE);
        $builder->alias('svc.alias', 'target.low', priority: ContainerBuilderInterface::PRIORITY_DEFAULT);
        $builder->singleton('svc.alias', static fn(): string => 'low-definition', priority: 99);

        // Factory and autowire also respect priority
        $builder->factory('svc.factory', static fn(): string => 'factory-high', priority: 20);
        $builder->factory('svc.factory', static fn(): string => 'factory-low', priority: 19);

        $builder->singleton(SampleService::class, static fn(): string => 'custom-override', priority: 50);
        $builder->autowire(SampleService::class, ['losing.autowire.tag'], shared: true, priority: 0);

        $container = $builder->build();

        self::assertSame('override-value', $container->get('svc.override'));
        self::assertSame(['override-value'], $container->tagged('winning.tag'));
        self::assertSame([], $container->tagged('losing.tag'));
        self::assertSame('second', $container->get('svc.tie'));
        self::assertSame('high-target', $container->get('svc.alias'));
        self::assertSame('factory-high', $container->get('svc.factory'));
        self::assertSame('custom-override', $container->get(SampleService::class));
        self::assertSame([], $container->tagged('losing.autowire.tag'));
    }

    public function testBuilderHasAndUntagInspectAndMutateRegistrations(): void
    {
        $builder = new ContainerBuilder();

        self::assertFalse($builder->has('missing'));

        $builder->singleton('concrete', static fn(): string => 'ok', ['group.a', 'group.b']);
        $builder->singleton('second', static fn(): string => 'two');
        $builder->tag('second', 'group.a', priority: 10);
        $builder->alias('valid.alias', 'concrete');
        $builder->alias('chained.alias', 'valid.alias');
        $builder->alias('dangling.alias', 'nonexistent');
        $builder->alias('cycle.a', 'cycle.b');
        $builder->alias('cycle.b', 'cycle.a');

        self::assertTrue($builder->has('concrete'));
        self::assertTrue($builder->has('valid.alias'));
        self::assertTrue($builder->has('chained.alias'));
        self::assertFalse($builder->has('dangling.alias'));
        self::assertFalse($builder->has('cycle.a'));

        // Untagging removes only the targeted service from that tag; missing tags/IDs are safe no-ops
        $builder->untag('concrete', 'group.a');
        $builder->untag('concrete', 'group.b');
        $builder->untag('missing', 'group.a');
        $builder->untag('concrete', 'nonexistent.tag');

        $container = $builder->build();

        self::assertSame(['two'], $container->tagged('group.a'));
        self::assertSame([], $container->tagged('group.b'));
    }

    public function testDecorateWrapsConcreteSingletonsFactoriesAndAutowiredServicesInPriorityOrder(): void
    {
        $builder = new ContainerBuilder();

        // Register decorators BEFORE the service itself to verify order independence
        $builder->decorate('pipeline', static fn(string $inner): string => $inner . '->high', priority: 100);
        $builder->decorate('pipeline', static fn(string $inner): string => $inner . '->default1', priority: 0);
        $builder->decorate('pipeline', static fn(string $inner): string => $inner . '->default2', priority: 0);
        $builder->decorate('pipeline', static fn(string $inner): string => $inner . '->low', priority: -10);

        $calls = 0;
        $builder->singleton('pipeline', static function () use (&$calls): string {
            ++$calls;

            return 'base';
        });

        // Factory decoration runs on every resolution
        $factoryCounter = 0;
        $builder->factory('counter', static function () use (&$factoryCounter): int {
            return ++$factoryCounter;
        });
        $builder->decorate('counter', static fn(int $inner): int => $inner * 10);

        // Autowired service decoration preserves autowiring and singleton caching
        $builder->singleton(ClockInterface::class, SystemClock::class);
        $builder->autowire(SampleService::class);
        $builder->autowire(AutowiredConsumer::class);
        $builder->decorate(
            AutowiredConsumer::class,
            static function (AutowiredConsumer $inner, TaggedContainerInterface $container): stdClass {
                $wrapper = new stdClass();
                $wrapper->inner = $inner;
                $wrapper->hasClock = $container->has(ClockInterface::class);

                return $wrapper;
            },
        );

        // Building twice does not mutate builder state or duplicate decorators
        $firstBuild = $builder->build();
        $container = $builder->build();

        // Lowest priority wraps innermost, highest wraps outermost (applied last -> executes first)
        self::assertSame('base->low->default1->default2->high', $firstBuild->get('pipeline'));
        $firstPipeline = $container->get('pipeline');
        $secondPipeline = $container->get('pipeline');
        self::assertSame('base->low->default1->default2->high', $firstPipeline);
        self::assertSame($firstPipeline, $secondPipeline);
        self::assertSame(2, $calls); // once per built container

        self::assertSame(10, $container->get('counter'));
        self::assertSame(20, $container->get('counter'));

        $wrapped1 = $container->get(AutowiredConsumer::class);
        $wrapped2 = $container->get(AutowiredConsumer::class);
        self::assertInstanceOf(stdClass::class, $wrapped1);
        self::assertSame($wrapped1, $wrapped2);
        self::assertInstanceOf(AutowiredConsumer::class, $wrapped1->inner);
        self::assertTrue($wrapped1->hasClock);
    }

    public function testDecorateOnAliasIsScopedToThatAliasAndPreservesSiblingAliasesAndSharedSemantics(): void
    {
        $builder = new ContainerBuilder();

        $instantiations = 0;
        $builder->singleton('db.audit', static function () use (&$instantiations): stdClass {
            ++$instantiations;
            $obj = new stdClass();
            $obj->kind = 'db-audit';

            return $obj;
        });
        $builder->alias('audit.logger', 'db.audit');
        $builder->alias('audit.repository', 'db.audit');

        $builder->decorate('audit.logger', static function (stdClass $inner): stdClass {
            $wrapper = new stdClass();
            $wrapper->kind = 'siem-wrapper';
            $wrapper->inner = $inner;

            return $wrapper;
        });

        // Factory alias preserves non-shared semantics when decorated
        $factoryCount = 0;
        $builder->factory('raw.factory', static function () use (&$factoryCount): int {
            return ++$factoryCount;
        });
        $builder->alias('aliased.factory', 'raw.factory');
        $builder->decorate('aliased.factory', static fn(int $inner): string => 'wrapped-' . $inner);

        $container = $builder->build();

        $logger1 = $container->get('audit.logger');
        $logger2 = $container->get('audit.logger');
        $repository = $container->get('audit.repository');
        $concrete = $container->get('db.audit');

        self::assertInstanceOf(stdClass::class, $logger1);
        self::assertInstanceOf(stdClass::class, $repository);
        self::assertSame($logger1, $logger2);
        self::assertSame('siem-wrapper', $logger1->kind);
        self::assertSame($concrete, $logger1->inner);
        self::assertSame($concrete, $repository);
        self::assertSame('db-audit', $repository->kind);
        self::assertSame(1, $instantiations);

        self::assertSame('wrapped-1', $container->get('aliased.factory'));
        self::assertSame('wrapped-2', $container->get('aliased.factory'));
    }

    public function testDecorateSupportsMultiHopChainedAliasesAndConcreteDecoratorsTogether(): void
    {
        $builder = new ContainerBuilder();

        $builder->singleton('concrete', static fn(): string => 'root');
        $builder->alias('hop.mid', 'concrete');
        $builder->alias('hop.top', 'hop.mid');
        $builder->alias('hop.passthrough', 'hop.top');

        $builder->decorate('concrete', static fn(string $v): string => $v . ':concrete');
        $builder->decorate('hop.mid', static fn(string $v): string => $v . ':mid');
        $builder->decorate('hop.top', static fn(string $v): string => $v . ':top');

        $container = $builder->build();

        self::assertTrue($container->has('hop.passthrough'));
        self::assertSame('root:concrete', $container->get('concrete'));
        self::assertSame('root:concrete:mid', $container->get('hop.mid'));
        self::assertSame('root:concrete:mid:top', $container->get('hop.top'));
        self::assertSame('root:concrete:mid:top', $container->get('hop.passthrough'));
    }

    public function testDecorateFailsFastOnUnregisteredTargetDanglingAliasAndAliasCycles(): void
    {
        $missingBuilder = new ContainerBuilder();
        $missingBuilder->decorate('does.not.exist', static fn(mixed $v): mixed => $v);

        try {
            $missingBuilder->build();
            self::fail('Expected ContainerException for unregistered decorated service.');
        } catch (ContainerException $e) {
            self::assertStringContainsString('Cannot decorate unregistered service "does.not.exist"', $e->getMessage());
        }

        $danglingBuilder = new ContainerBuilder();
        $danglingBuilder->alias('broken.alias', 'missing.target');
        $danglingBuilder->decorate('broken.alias', static fn(mixed $v): mixed => $v);

        try {
            $danglingBuilder->build();
            self::fail('Expected ContainerException for decorated dangling alias.');
        } catch (ContainerException $e) {
            self::assertStringContainsString('broken.alias', $e->getMessage());
            self::assertStringContainsString('missing.target', $e->getMessage());
        }

        $cycleBuilder = new ContainerBuilder();
        $cycleBuilder->alias('loop.entry', 'loop.a');
        $cycleBuilder->alias('loop.a', 'loop.b');
        $cycleBuilder->alias('loop.b', 'loop.a');
        $cycleBuilder->decorate('loop.entry', static fn(mixed $v): mixed => $v);

        try {
            $cycleBuilder->build();
            self::fail('Expected CircularDependencyException for decorated cyclic alias.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['loop.a', 'loop.b', 'loop.a'], $e->cycle());
        }
    }

    public function testDecoratorExceptionsAndSelfReferenceCyclesAreHandledCleanly(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('throws.runtime', static fn(): string => 'ok');
        $builder->decorate('throws.runtime', static function (): never {
            throw new RuntimeException('decorator boom');
        });

        $builder->singleton('throws.container', static fn(): string => 'ok');
        $builder->decorate('throws.container', static function (): never {
            throw NotFoundException::forService('dep.missing');
        });

        $builder->singleton('self.cycle', static fn(): string => 'ok');
        $builder->decorate('self.cycle', static fn(string $inner, ContainerInterface $c): mixed => $c->get('self.cycle'));

        $container = $builder->build();

        try {
            $container->get('throws.runtime');
            self::fail('Expected ContainerException when decorator throws RuntimeException.');
        } catch (ContainerException $e) {
            self::assertStringContainsString('Failed to decorate service "throws.runtime"', $e->getMessage());
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertSame('decorator boom', $e->getPrevious()->getMessage());
        }

        try {
            $container->get('throws.container');
            self::fail('Expected NotFoundException to pass through undecorated.');
        } catch (NotFoundException $e) {
            self::assertStringContainsString('dep.missing', $e->getMessage());
        }

        try {
            $container->get('self.cycle');
            self::fail('Expected CircularDependencyException for self-referencing decorator.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['self.cycle', 'self.cycle'], $e->cycle());
        }
    }
}
