<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Audit;

use DateTimeImmutable;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Security\ActorType;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class AuditRecordTest extends TestCase
{
    public function testConstructsWithAllFields(): void
    {
        $occurredAt = new DateTimeImmutable('2026-11-22T22:00:00+00:00');
        $record = new AuditRecord(
            id: 'audit-001',
            occurredAt: $occurredAt,
            actorId: 'agent:claude',
            actorType: ActorType::Agent,
            onBehalfOf: 'user:42',
            sessionId: 'sess-xyz',
            operation: 'entity.update',
            target: 'node:123',
            dryRun: true,
            success: true,
            beforeHash: 'sha256:before',
            afterHash: 'sha256:after',
            correlationId: 'corr-999',
            metadata: ['source' => 'mcp', 'latencyMs' => 14],
        );

        self::assertSame('audit-001', $record->id);
        self::assertSame($occurredAt, $record->occurredAt);
        self::assertSame('agent:claude', $record->actorId);
        self::assertSame(ActorType::Agent, $record->actorType);
        self::assertSame('user:42', $record->onBehalfOf);
        self::assertSame('sess-xyz', $record->sessionId);
        self::assertSame('entity.update', $record->operation);
        self::assertSame('node:123', $record->target);
        self::assertTrue($record->dryRun);
        self::assertTrue($record->success);
        self::assertSame('sha256:before', $record->beforeHash);
        self::assertSame('sha256:after', $record->afterHash);
        self::assertSame('corr-999', $record->correlationId);
        self::assertSame(['source' => 'mcp', 'latencyMs' => 14], $record->metadata);
    }

    public function testConstructsWithNullableAndDefaultFields(): void
    {
        $occurredAt = new DateTimeImmutable('2026-11-22T22:00:00+00:00');
        $record = new AuditRecord(
            id: 'audit-002',
            occurredAt: $occurredAt,
            actorId: 'system',
            actorType: ActorType::System,
            onBehalfOf: null,
            sessionId: null,
            operation: 'config.read',
            target: null,
            dryRun: false,
            success: false,
        );

        self::assertNull($record->onBehalfOf);
        self::assertNull($record->sessionId);
        self::assertNull($record->target);
        self::assertFalse($record->dryRun);
        self::assertFalse($record->success);
        self::assertNull($record->beforeHash);
        self::assertNull($record->afterHash);
        self::assertNull($record->correlationId);
        self::assertSame([], $record->metadata);
    }

    public function testIsFinalReadonlyClass(): void
    {
        $reflection = new ReflectionClass(AuditRecord::class);

        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
    }
}
