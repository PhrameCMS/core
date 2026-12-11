<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Operation;

use DateTimeImmutable;
use InvalidArgumentException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class OperationDtosTest extends TestCase
{
    public function testOperationMetadataConstructionAndDefaults(): void
    {
        $inputSchema = [
            'type' => 'object',
            'required' => ['title'],
            'properties' => ['title' => ['type' => 'string']],
        ];
        $outputSchema = [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'string']],
        ];

        $defaultMeta = new OperationMetadata(
            name: 'entity.get',
            description: 'Fetch an entity by ID',
            inputSchema: $inputSchema,
            outputSchema: $outputSchema,
        );

        self::assertSame('entity.get', $defaultMeta->name);
        self::assertSame('Fetch an entity by ID', $defaultMeta->description);
        self::assertSame($inputSchema, $defaultMeta->inputSchema);
        self::assertSame($outputSchema, $defaultMeta->outputSchema);
        self::assertSame([], $defaultMeta->requiredPermissions);
        self::assertFalse($defaultMeta->mutatesState);
        self::assertFalse($defaultMeta->supportsDryRun);
        self::assertTrue($defaultMeta->supportsProposals);

        $mutatingMeta = new OperationMetadata(
            name: 'entity.create',
            description: 'Create an entity',
            inputSchema: $inputSchema,
            outputSchema: $outputSchema,
            requiredPermissions: ['entity.create'],
            mutatesState: true,
            supportsDryRun: true,
            supportsProposals: false,
        );

        self::assertSame(['entity.create'], $mutatingMeta->requiredPermissions);
        self::assertTrue($mutatingMeta->mutatesState);
        self::assertTrue($mutatingMeta->supportsDryRun);
        self::assertFalse($mutatingMeta->supportsProposals);
    }

    public function testExecutionContextAndOperationRequest(): void
    {
        $actor = $this->createActor('user:1', ActorType::Human, ['entity.create']);
        $timestamp = new DateTimeImmutable('2026-11-22T22:15:00+00:00');

        $context = new ExecutionContext(
            actor: $actor,
            correlationId: 'req-123',
            dryRun: true,
            idempotencyKey: 'idem-456',
            timestamp: $timestamp,
        );

        self::assertSame($actor, $context->actor);
        self::assertSame('req-123', $context->correlationId);
        self::assertTrue($context->dryRun);
        self::assertSame('idem-456', $context->idempotencyKey);
        self::assertSame($timestamp, $context->timestamp);

        $defaultContext = new ExecutionContext(actor: $actor, correlationId: 'req-124');
        self::assertFalse($defaultContext->dryRun);
        self::assertNull($defaultContext->idempotencyKey);
        self::assertInstanceOf(DateTimeImmutable::class, $defaultContext->timestamp);
        self::assertSame('UTC', $defaultContext->timestamp->getTimezone()->getName());

        $request = new OperationRequest(
            operation: 'entity.create',
            input: ['title' => 'Hello PhrameCMS'],
            context: $context,
        );

        self::assertSame('entity.create', $request->operation);
        self::assertSame(['title' => 'Hello PhrameCMS'], $request->input);
        self::assertSame($context, $request->context);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBlankStringProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'spaces only' => ['   '];
        yield 'tab and newline' => ["\t\n"];
        yield 'mixed whitespace' => [" \t\n "];
    }

    #[DataProvider('invalidBlankStringProvider')]
    public function testExecutionContextRejectsEmptyOrWhitespaceCorrelationId(string $invalidCorrelationId): void
    {
        $actor = $this->createActor('user:1', ActorType::Human, []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Correlation ID must not be empty or whitespace-only.');

        new ExecutionContext(actor: $actor, correlationId: $invalidCorrelationId);
    }

    #[DataProvider('invalidBlankStringProvider')]
    public function testExecutionContextRejectsEmptyOrWhitespaceIdempotencyKey(string $invalidIdempotencyKey): void
    {
        $actor = $this->createActor('user:1', ActorType::Human, []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency key must not be empty or whitespace-only.');

        new ExecutionContext(
            actor: $actor,
            correlationId: 'corr-1',
            idempotencyKey: $invalidIdempotencyKey,
        );
    }

    public function testExecutionContextPreservesNonEmptyPaddedValuesVerbatimAndAllowsNullIdempotencyKey(): void
    {
        $actor = $this->createActor('user:1', ActorType::Human, []);

        $padded = new ExecutionContext(
            actor: $actor,
            correlationId: ' corr-1 ',
            idempotencyKey: ' key-1 ',
        );

        self::assertSame(' corr-1 ', $padded->correlationId);
        self::assertSame(' key-1 ', $padded->idempotencyKey);

        $nullKey = new ExecutionContext(
            actor: $actor,
            correlationId: 'corr-2',
            idempotencyKey: null,
        );

        self::assertNull($nullKey->idempotencyKey);
    }

    public function testOperationResultConstructionAndDefaults(): void
    {
        $defaultResult = new OperationResult();
        self::assertSame([], $defaultResult->data);
        self::assertFalse($defaultResult->dryRun);
        self::assertNull($defaultResult->diff);
        self::assertNull($defaultResult->target);
        self::assertNull($defaultResult->beforeHash);
        self::assertNull($defaultResult->afterHash);
        self::assertSame([], $defaultResult->meta);

        $result = new OperationResult(
            data: ['id' => 'node:1', 'title' => 'Updated'],
            dryRun: true,
            diff: ['title' => ['before' => 'Old', 'after' => 'Updated']],
            target: 'node:1',
            beforeHash: 'sha256:old',
            afterHash: 'sha256:new',
            meta: ['replayed' => false],
        );

        self::assertSame(['id' => 'node:1', 'title' => 'Updated'], $result->data);
        self::assertTrue($result->dryRun);
        self::assertSame(['title' => ['before' => 'Old', 'after' => 'Updated']], $result->diff);
        self::assertSame('node:1', $result->target);
        self::assertSame('sha256:old', $result->beforeHash);
        self::assertSame('sha256:new', $result->afterHash);
        self::assertSame(['replayed' => false], $result->meta);
    }

    public function testOperationDtosAreFinalReadonly(): void
    {
        foreach ([
            OperationMetadata::class,
            ExecutionContext::class,
            OperationRequest::class,
            OperationResult::class,
        ] as $class) {
            $reflection = new ReflectionClass($class);
            self::assertTrue($reflection->isFinal(), $class . ' should be final.');
            self::assertTrue($reflection->isReadOnly(), $class . ' should be readonly.');
        }
    }

    /**
     * @param list<string> $scopes
     */
    private function createActor(string $id, ActorType $type, array $scopes): ActorInterface
    {
        return new readonly class ($id, $type, $scopes) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private ActorType $type,
                private array $scopes,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return $this->type;
            }

            public function scopes(): array
            {
                return $this->scopes;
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
    }
}
