<?php

declare(strict_types=1);

namespace PhrameCms\Core\Module;

use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\CircularDependencyException;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\MissingDependencyException;
use SplMinHeap;

final class ModuleResolver
{
    /**
     * Resolves modules in deterministic topological dependency order (dependencies before dependents).
     *
     * Uses Kahn's algorithm with a min-heap keyed by input registration index so that whenever
     * multiple modules have all dependencies satisfied simultaneously, their original declaration
     * order is preserved deterministically.
     *
     * @param iterable<ModuleInterface> $modules
     *
     * @return list<ModuleInterface>
     *
     * @throws CoreException If a module name is empty or duplicated
     * @throws MissingDependencyException If a module declares a dependency that is not registered
     * @throws CircularDependencyException If a circular module dependency is detected
     */
    public function resolve(iterable $modules): array
    {
        /** @var list<ModuleInterface> $moduleList */
        $moduleList = [];
        /** @var list<string> $names */
        $names = [];
        /** @var array<string, int> $nameToIndex */
        $nameToIndex = [];

        foreach ($modules as $module) {
            $name = $module->name();

            if (trim($name) === '') {
                throw new CoreException('Module name must be a non-empty string.');
            }

            if (isset($nameToIndex[$name])) {
                throw new CoreException(sprintf('Duplicate module name "%s".', $name));
            }

            $index = count($moduleList);
            $moduleList[] = $module;
            $names[] = $name;
            $nameToIndex[$name] = $index;
        }

        $count = count($moduleList);

        if ($count === 0) {
            return [];
        }

        /** @var array<int, list<int>> $dependencies */
        $dependencies = [];
        /** @var array<int, list<int>> $dependents */
        $dependents = [];
        /** @var array<int, int> $inDegree */
        $inDegree = [];

        for ($i = 0; $i < $count; ++$i) {
            $dependencies[$i] = [];
            $dependents[$i] = [];
            $inDegree[$i] = 0;
        }

        for ($i = 0; $i < $count; ++$i) {
            /** @var array<int, true> $seenDeps */
            $seenDeps = [];

            foreach ($moduleList[$i]->dependencies() as $dependencyName) {
                if (!isset($nameToIndex[$dependencyName])) {
                    throw MissingDependencyException::forModule($names[$i], $dependencyName);
                }

                $depIndex = $nameToIndex[$dependencyName];

                if (isset($seenDeps[$depIndex])) {
                    continue;
                }

                $seenDeps[$depIndex] = true;
                $dependencies[$i][] = $depIndex;
                $dependents[$depIndex][] = $i;
                ++$inDegree[$i];
            }
        }

        /** @var SplMinHeap<int> $ready */
        $ready = new SplMinHeap();

        for ($i = 0; $i < $count; ++$i) {
            if ($inDegree[$i] === 0) {
                $ready->insert($i);
            }
        }

        /** @var list<ModuleInterface> $resolved */
        $resolved = [];

        while (!$ready->isEmpty()) {
            $current = $ready->extract();
            $resolved[] = $moduleList[$current];

            foreach ($dependents[$current] as $dependent) {
                --$inDegree[$dependent];

                if ($inDegree[$dependent] === 0) {
                    $ready->insert($dependent);
                }
            }
        }

        if (count($resolved) < $count) {
            throw CircularDependencyException::fromCycle(
                $this->extractCycle($names, $dependencies, $inDegree),
            );
        }

        return $resolved;
    }

    /**
     * Extracts a deterministic elementary cycle from the unresolved dependency subgraph.
     *
     * @param list<string> $names
     * @param array<int, list<int>> $dependencies
     * @param array<int, int> $inDegree
     *
     * @return list<string>
     */
    private function extractCycle(array $names, array $dependencies, array $inDegree): array
    {
        $start = null;
        $count = count($names);

        for ($i = 0; $i < $count; ++$i) {
            if ($inDegree[$i] > 0) {
                $start = $i;
                break;
            }
        }

        if ($start === null) {
            return [];
        }

        /** @var list<int> $path */
        $path = [];
        /** @var array<int, int> $positionInPath */
        $positionInPath = [];
        $current = $start;

        while (true) {
            if (isset($positionInPath[$current])) {
                $cycleIndices = array_slice($path, $positionInPath[$current]);
                $cycleIndices[] = $current;

                return array_map(
                    static fn(int $index): string => $names[$index],
                    $cycleIndices,
                );
            }

            $positionInPath[$current] = count($path);
            $path[] = $current;

            $next = null;

            foreach ($dependencies[$current] as $depIndex) {
                if ($inDegree[$depIndex] > 0) {
                    $next = $depIndex;
                    break;
                }
            }

            if ($next === null) {
                return [];
            }

            $current = $next;
        }
    }
}
