<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Operation;

use PhrameCms\Core\Operation\OperationMetadata;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

final class OperationMetadataTest extends TestCase
{
    public function testDefaultDiscoveryPermissionPatternsIsEmptyList(): void
    {
        $metadata = new OperationMetadata(
            name: 'auth.whoami',
            description: 'Return the authenticated actor',
            inputSchema: ['type' => 'object'],
            outputSchema: ['type' => 'object'],
        );

        self::assertSame([], $metadata->discoveryPermissionPatterns);
        self::assertSame([], $metadata->requiredPermissions);
        self::assertFalse($metadata->mutatesState);
        self::assertFalse($metadata->supportsDryRun);
    }

    public function testBackwardCompatiblePositionalConstructionDefaultsDiscoveryPatterns(): void
    {
        $metadata = new OperationMetadata(
            'entity.update',
            'Update an entity',
            ['type' => 'object'],
            ['type' => 'object'],
            ['entity.access'],
            true,
            true,
        );

        self::assertSame(['entity.access'], $metadata->requiredPermissions);
        self::assertTrue($metadata->mutatesState);
        self::assertTrue($metadata->supportsDryRun);
        self::assertSame([], $metadata->discoveryPermissionPatterns);
    }

    public function testCustomDiscoveryPermissionPatternsArePreservedImmutably(): void
    {
        $patterns = ['config.write', 'config.*.write', 'entity.*.*.delete'];

        $metadata = new OperationMetadata(
            name: 'config.set',
            description: 'Update configuration item',
            inputSchema: ['type' => 'object'],
            outputSchema: ['type' => 'object'],
            requiredPermissions: [],
            mutatesState: true,
            supportsDryRun: true,
            discoveryPermissionPatterns: $patterns,
        );

        // Mutating the caller's array does not affect the stored property (PHP value semantics + readonly DTO).
        $patterns[] = 'config.delete';

        self::assertSame(
            ['config.write', 'config.*.write', 'entity.*.*.delete'],
            $metadata->discoveryPermissionPatterns,
        );

        $reflection = new ReflectionClass(OperationMetadata::class);
        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());

        $property = new ReflectionProperty(OperationMetadata::class, 'discoveryPermissionPatterns');
        self::assertTrue($property->isReadOnly());
        self::assertTrue($property->isPublic());
    }
}
