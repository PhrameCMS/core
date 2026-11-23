<?php

declare(strict_types=1);

namespace Phrame\Core\Tests;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

final class BootstrapSmokeTest extends TestCase
{
    public function testPsr4AutoloadingIsConfigured(): void
    {
        self::assertTrue(class_exists(self::class));

        $vendorDir = realpath(dirname(__DIR__) . '/vendor');
        self::assertNotFalse($vendorDir);

        $loaders = ClassLoader::getRegisteredLoaders();
        self::assertArrayHasKey($vendorDir, $loaders);

        $prefixes = $loaders[$vendorDir]->getPrefixesPsr4();
        self::assertArrayHasKey('Phrame\\Core\\', $prefixes);
        self::assertArrayHasKey('Phrame\\Core\\Tests\\', $prefixes);

        $expectedSrc = realpath(dirname(__DIR__) . '/src');
        $expectedTests = realpath(dirname(__DIR__) . '/tests');
        self::assertNotFalse($expectedSrc);
        self::assertNotFalse($expectedTests);

        $srcPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['Phrame\\Core\\'],
        );
        $testsPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['Phrame\\Core\\Tests\\'],
        );

        self::assertContains($expectedSrc, $srcPaths);
        self::assertContains($expectedTests, $testsPaths);
    }

    public function testRuntimePsrInterfacesAreAutoloadable(): void
    {
        self::assertTrue(interface_exists(ClockInterface::class));
        self::assertTrue(interface_exists(ContainerInterface::class));
        self::assertTrue(interface_exists(EventDispatcherInterface::class));
        self::assertTrue(interface_exists(LoggerInterface::class));
    }
}
