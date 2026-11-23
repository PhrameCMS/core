<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Module;

use Generator;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\MissingDependencyException;
use PhrameCms\Core\Module\ModuleResolver;
use PhrameCms\Core\Tests\Module\Fixture\RecordingModule;
use PHPUnit\Framework\TestCase;

final class ModuleResolverTest extends TestCase
{
    public function testResolvesEmptyIterable(): void
    {
        $resolver = new ModuleResolver();

        self::assertSame([], $resolver->resolve([]));
    }

    public function testResolvesDiamondDependencyGraphDeterministically(): void
    {
        $moduleD = new RecordingModule('D', ['B', 'C']);
        $moduleB = new RecordingModule('B', ['A']);
        $moduleC = new RecordingModule('C', ['A']);
        $moduleA = new RecordingModule('A');

        $resolver = new ModuleResolver();
        $resolved = $resolver->resolve([$moduleD, $moduleB, $moduleC, $moduleA]);

        self::assertSame(['A', 'B', 'C', 'D'], $this->extractNames($resolved));
        self::assertSame([$moduleA, $moduleB, $moduleC, $moduleD], $resolved);
    }

    public function testPreservesDeclarationOrderForIndependentModules(): void
    {
        $moduleZ = new RecordingModule('z');
        $moduleA = new RecordingModule('a');
        $moduleM = new RecordingModule('m');

        $resolver = new ModuleResolver();
        $resolved = $resolver->resolve([$moduleZ, $moduleA, $moduleM]);

        self::assertSame(['z', 'a', 'm'], $this->extractNames($resolved));
    }

    public function testPreservesDeclarationOrderWhenMultipleDependentsBecomeReady(): void
    {
        $moduleD = new RecordingModule('D', ['C', 'B']);
        $moduleC = new RecordingModule('C', ['A']);
        $moduleB = new RecordingModule('B', ['A']);
        $moduleA = new RecordingModule('A');

        $resolver = new ModuleResolver();
        $resolved = $resolver->resolve([$moduleD, $moduleC, $moduleB, $moduleA]);

        self::assertSame(['A', 'C', 'B', 'D'], $this->extractNames($resolved));
    }

    public function testDeduplicatesRepeatedDependenciesWithinSingleModule(): void
    {
        $moduleB = new RecordingModule('B', ['A', 'A', 'A']);
        $moduleA = new RecordingModule('A');

        $resolver = new ModuleResolver();
        $resolved = $resolver->resolve([$moduleB, $moduleA]);

        self::assertSame(['A', 'B'], $this->extractNames($resolved));
    }

    public function testAcceptsGeneratorIterable(): void
    {
        $generator = (static function (): Generator {
            yield new RecordingModule('child', ['parent']);
            yield new RecordingModule('parent');
        })();

        $resolver = new ModuleResolver();
        $resolved = $resolver->resolve($generator);

        self::assertSame(['parent', 'child'], $this->extractNames($resolved));
    }

    public function testHandlesNumericStringModuleNamesWithoutKeyCoercion(): void
    {
        $module20 = new RecordingModule('20', ['10']);
        $module10 = new RecordingModule('10');

        $resolver = new ModuleResolver();
        $resolved = $resolver->resolve([$module20, $module10]);

        self::assertSame(['10', '20'], $this->extractNames($resolved));
    }

    public function testThrowsMissingDependencyExceptionNamingBothModules(): void
    {
        $module = new RecordingModule('phrame/entity', ['phrame/database']);
        $resolver = new ModuleResolver();

        try {
            $resolver->resolve([$module]);
            self::fail('Expected MissingDependencyException to be thrown.');
        } catch (MissingDependencyException $e) {
            self::assertSame('phrame/entity', $e->module());
            self::assertSame('phrame/database', $e->missingDependency());
            self::assertStringContainsString('phrame/entity', $e->getMessage());
            self::assertStringContainsString('phrame/database', $e->getMessage());
        }
    }

    public function testRejectsDuplicateModuleNames(): void
    {
        $resolver = new ModuleResolver();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Duplicate module name "phrame/core".');

        $resolver->resolve([
            new RecordingModule('phrame/core'),
            new RecordingModule('phrame/core'),
        ]);
    }

    public function testRejectsEmptyOrWhitespaceModuleName(): void
    {
        $resolver = new ModuleResolver();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Module name must be a non-empty string.');

        $resolver->resolve([new RecordingModule('   ')]);
    }

    public function testDetectsSelfCircularDependency(): void
    {
        $resolver = new ModuleResolver();

        try {
            $resolver->resolve([new RecordingModule('A', ['A'])]);
            self::fail('Expected CircularDependencyException to be thrown.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['A', 'A'], $e->cycle());
            self::assertStringContainsString('A -> A', $e->getMessage());
        }
    }

    public function testDetectsTwoNodeCircularDependency(): void
    {
        $resolver = new ModuleResolver();

        try {
            $resolver->resolve([
                new RecordingModule('A', ['B']),
                new RecordingModule('B', ['A']),
            ]);
            self::fail('Expected CircularDependencyException to be thrown.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['A', 'B', 'A'], $e->cycle());
            self::assertStringContainsString('A -> B -> A', $e->getMessage());
        }
    }

    public function testDetectsThreeNodeCircularDependency(): void
    {
        $resolver = new ModuleResolver();

        try {
            $resolver->resolve([
                new RecordingModule('A', ['B']),
                new RecordingModule('B', ['C']),
                new RecordingModule('C', ['A']),
            ]);
            self::fail('Expected CircularDependencyException to be thrown.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['A', 'B', 'C', 'A'], $e->cycle());
            self::assertStringContainsString('A -> B -> C -> A', $e->getMessage());
        }
    }

    public function testExtractsExactCycleExcludingNonCycleDependentsAndResolvedNodes(): void
    {
        $resolver = new ModuleResolver();

        try {
            $resolver->resolve([
                new RecordingModule('entry', ['A']),
                new RecordingModule('A', ['base', 'B']),
                new RecordingModule('B', ['A']),
                new RecordingModule('base'),
            ]);
            self::fail('Expected CircularDependencyException to be thrown.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['A', 'B', 'A'], $e->cycle());
            self::assertStringContainsString('A -> B -> A', $e->getMessage());
            self::assertStringNotContainsString('entry', $e->getMessage());
            self::assertStringNotContainsString('base', $e->getMessage());
        }
    }

    public function testNumericStringCycleNamesPreserveStringTypes(): void
    {
        $resolver = new ModuleResolver();

        try {
            $resolver->resolve([
                new RecordingModule('100', ['200']),
                new RecordingModule('200', ['100']),
            ]);
            self::fail('Expected CircularDependencyException to be thrown.');
        } catch (CircularDependencyException $e) {
            self::assertSame(['100', '200', '100'], $e->cycle());
            self::assertStringContainsString('100 -> 200 -> 100', $e->getMessage());
        }
    }

    /**
     * @param list<ModuleInterface> $modules
     *
     * @return list<string>
     */
    private function extractNames(array $modules): array
    {
        return array_map(
            static fn(ModuleInterface $module): string => $module->name(),
            $modules,
        );
    }
}
