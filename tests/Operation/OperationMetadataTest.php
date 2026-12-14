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
        self::assertTrue($metadata->supportsProposals);
        self::assertTrue($metadata->supportsIdempotencyReplay);
    }

    public function testBackwardCompatiblePositionalConstructionDefaultsDiscoveryPatternsAndSupportsProposals(): void
    {
        $sevenArgMetadata = new OperationMetadata(
            'entity.update',
            'Update an entity',
            ['type' => 'object'],
            ['type' => 'object'],
            ['entity.access'],
            true,
            true,
        );

        self::assertSame(['entity.access'], $sevenArgMetadata->requiredPermissions);
        self::assertTrue($sevenArgMetadata->mutatesState);
        self::assertTrue($sevenArgMetadata->supportsDryRun);
        self::assertSame([], $sevenArgMetadata->discoveryPermissionPatterns);
        self::assertTrue($sevenArgMetadata->supportsProposals);
        self::assertTrue($sevenArgMetadata->supportsIdempotencyReplay);

        $eightArgMetadata = new OperationMetadata(
            'config.set',
            'Set config',
            ['type' => 'object'],
            ['type' => 'object'],
            [],
            true,
            true,
            ['config.write'],
        );

        self::assertSame(['config.write'], $eightArgMetadata->discoveryPermissionPatterns);
        self::assertTrue($eightArgMetadata->supportsProposals);
        self::assertTrue($eightArgMetadata->supportsIdempotencyReplay);

        $nineArgMetadata = new OperationMetadata(
            'user.set_password',
            'Set user password',
            ['type' => 'object'],
            ['type' => 'object'],
            ['user.write'],
            true,
            true,
            [],
            false,
        );

        self::assertFalse($nineArgMetadata->supportsProposals);
        self::assertTrue($nineArgMetadata->supportsIdempotencyReplay);

        $tenArgMetadata = new OperationMetadata(
            'agent_token.create',
            'Create agent token',
            ['type' => 'object'],
            ['type' => 'object'],
            ['agent_token.manage'],
            true,
            false,
            [],
            false,
            false,
        );

        self::assertFalse($tenArgMetadata->supportsProposals);
        self::assertFalse($tenArgMetadata->supportsIdempotencyReplay);
    }

    public function testSupportsIdempotencyReplayCanBeOptedOutAndIsReadonly(): void
    {
        $metadata = new OperationMetadata(
            name: 'agent_token.create',
            description: 'Create one-time agent token',
            inputSchema: ['type' => 'object'],
            outputSchema: ['type' => 'object'],
            requiredPermissions: ['agent_token.manage'],
            mutatesState: true,
            supportsProposals: false,
            supportsIdempotencyReplay: false,
        );

        self::assertFalse($metadata->supportsIdempotencyReplay);

        $property = new ReflectionProperty(OperationMetadata::class, 'supportsIdempotencyReplay');
        self::assertTrue($property->isReadOnly());
        self::assertTrue($property->isPublic());
    }

    public function testSupportsProposalsCanBeOptedOutAndIsReadonly(): void
    {
        $metadata = new OperationMetadata(
            name: 'user.set_password',
            description: 'Set a user password',
            inputSchema: ['type' => 'object'],
            outputSchema: ['type' => 'object'],
            requiredPermissions: ['user.write'],
            mutatesState: true,
            supportsDryRun: true,
            supportsProposals: false,
        );

        self::assertTrue($metadata->mutatesState);
        self::assertTrue($metadata->supportsDryRun);
        self::assertFalse($metadata->supportsProposals);

        $property = new ReflectionProperty(OperationMetadata::class, 'supportsProposals');
        self::assertTrue($property->isReadOnly());
        self::assertTrue($property->isPublic());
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
