<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container;

use PhrameCms\Core\Container\Container;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Exception\NotFoundException;
use PhrameCms\Core\Tests\Container\Fixture\AbstractService;
use PhrameCms\Core\Tests\Container\Fixture\RequiredArgService;
use PhrameCms\Core\Tests\Container\Fixture\SampleService;
use PhrameCms\Core\Tests\Container\Fixture\StaticFactory;
use PHPUnit\Framework\TestCase;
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

        foreach (['unknown.class', 'abstract.class', 'required.arg'] as $id) {
            try {
                $container->get($id);
                self::fail(sprintf('Expected ContainerException for "%s".', $id));
            } catch (ContainerException $e) {
                self::assertInstanceOf(ContainerExceptionInterface::class, $e);
            }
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
}
