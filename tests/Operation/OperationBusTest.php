<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Operation;

use Closure;
use DateTimeImmutable;
use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Audit\InMemoryAuditLogger;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\DomainErrorCategory;
use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\InMemoryIdempotencyStore;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use stdClass;

final class OperationBusTest extends TestCase
{
    public function testFullHappyPathExecutionAndAuditRecordVerification(): void
    {
        $fixedNow = new DateTimeImmutable('2026-11-23T08:00:00+00:00');
        $auditLogger = new InMemoryAuditLogger();
        $invocations = 0;

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.create',
                description: 'Create an entity',
                inputSchema: [
                    'type' => 'object',
                    'required' => ['title'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 3],
                    ],
                    'additionalProperties' => false,
                ],
                outputSchema: ['type' => 'object'],
                requiredPermissions: ['entity.create'],
                mutatesState: true,
                supportsDryRun: true,
            ),
            handler: static function (array $input, ExecutionContext $context) use (&$invocations): OperationResult {
                ++$invocations;

                return new OperationResult(
                    data: ['id' => 'node:1', 'title' => $input['title']],
                    dryRun: $context->dryRun,
                    target: 'node:1',
                    beforeHash: 'sha256:before',
                    afterHash: 'sha256:after',
                );
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: new InMemoryIdempotencyStore(),
            clock: $this->createFixedClock($fixedNow),
        );

        $actor = $this->createActor(
            id: 'agent:claude',
            type: ActorType::Agent,
            scopes: ['entity.create'],
            onBehalfOf: 'user:42',
            sessionId: 'sess-001',
        );

        $context = new ExecutionContext(
            actor: $actor,
            correlationId: 'corr-123',
            dryRun: false,
            idempotencyKey: 'idem-001',
            timestamp: $fixedNow,
        );

        $result = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: ['title' => 'Hello PhrameCMS'],
            context: $context,
        ));

        self::assertSame(1, $invocations);
        self::assertSame(['id' => 'node:1', 'title' => 'Hello PhrameCMS'], $result->data);
        self::assertFalse($result->dryRun);
        self::assertSame('node:1', $result->target);

        self::assertCount(1, $auditLogger->all());
        $record = $auditLogger->last();
        self::assertNotNull($record);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $record->id,
        );
        self::assertSame($fixedNow, $record->occurredAt);
        self::assertSame('agent:claude', $record->actorId);
        self::assertSame(ActorType::Agent, $record->actorType);
        self::assertSame('user:42', $record->onBehalfOf);
        self::assertSame('sess-001', $record->sessionId);
        self::assertSame('entity.create', $record->operation);
        self::assertSame('node:1', $record->target);
        self::assertFalse($record->dryRun);
        self::assertTrue($record->success);
        self::assertSame('sha256:before', $record->beforeHash);
        self::assertSame('sha256:after', $record->afterHash);
        self::assertSame('corr-123', $record->correlationId);
        self::assertSame([
            'replayed' => false,
            'idempotency_key' => 'idem-001',
        ], $record->metadata);
        self::assertArrayNotHasKey('idempotencyKey', $record->metadata);
    }

    public function testPipelineExecutesAllStepsInDeterministicOrder(): void
    {
        /** @var list<string> $trace */
        $trace = [];
        $recordStep = static function (string $step) use (&$trace): void {
            $trace[] = $step;
        };

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'trace.op',
                description: 'Trace order',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                requiredPermissions: ['trace.run'],
                mutatesState: true,
                supportsDryRun: true,
            ),
            handler: static function (array $input, ExecutionContext $context) use ($recordStep): OperationResult {
                $recordStep('6:execute');

                return new OperationResult(data: ['ok' => true]);
            },
        );

        $policy = new readonly class ($recordStep) implements PolicyEnforcerInterface {
            /**
             * @param Closure(string): void $recordStep
             */
            public function __construct(private Closure $recordStep) {}

            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                ($this->recordStep)('2:policy');
            }
        };

        $validator = new readonly class ($recordStep) implements SchemaValidatorInterface {
            /**
             * @param Closure(string): void $recordStep
             */
            public function __construct(private Closure $recordStep) {}

            public function validate(array $data, array $jsonSchema): ValidationResult
            {
                ($this->recordStep)('4:validate');

                return ValidationResult::valid();
            }
        };

        $idempotencyStore = new class ($recordStep) implements IdempotencyStoreInterface {
            private readonly InMemoryIdempotencyStore $inner;

            /**
             * @param Closure(string): void $recordStep
             */
            public function __construct(private readonly Closure $recordStep)
            {
                $this->inner = new InMemoryIdempotencyStore();
            }

            public function get(string $actorId, string $operation, string $key, ?string $inputHash = null): ?OperationResult
            {
                ($this->recordStep)('5:idempotency.get');

                return $this->inner->get($actorId, $operation, $key, $inputHash);
            }

            public function put(
                string $actorId,
                string $operation,
                string $key,
                OperationResult $result,
                ?string $inputHash = null,
            ): void {
                ($this->recordStep)('7:idempotency.put');
                $this->inner->put($actorId, $operation, $key, $result, $inputHash);
            }
        };

        $auditLogger = new readonly class ($recordStep) implements AuditLoggerInterface {
            /**
             * @param Closure(string): void $recordStep
             */
            public function __construct(private Closure $recordStep) {}

            public function record(AuditRecord $record): void
            {
                ($this->recordStep)('8:audit');
            }
        };

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: $policy,
            schemaValidator: $validator,
            auditLogger: $auditLogger,
            idempotencyStore: $idempotencyStore,
        );

        $bus->execute(new OperationRequest(
            operation: 'trace.op',
            input: [],
            context: new ExecutionContext(
                actor: $this->createActor('user:1'),
                correlationId: 'corr-order',
                dryRun: false,
                idempotencyKey: 'key-1',
            ),
        ));

        self::assertSame([
            '2:policy',
            '4:validate',
            '5:idempotency.get',
            '6:execute',
            '7:idempotency.put',
            '8:audit',
        ], $trace);
    }

    public function testPassesExactContextToPolicyEnforcerOnLiveAndDryRunRequests(): void
    {
        $policy = new class implements PolicyEnforcerInterface {
            /** @var list<array{actor: ActorInterface, operation: string, requiredPermissions: list<string>, context: array<string, mixed>}> */
            public array $calls = [];

            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $this->calls[] = [
                    'actor' => $actor,
                    'operation' => $operation,
                    'requiredPermissions' => $requiredPermissions,
                    'context' => $context,
                ];
            }
        };

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.update',
                description: 'Update entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                requiredPermissions: ['entity.update'],
                mutatesState: true,
                supportsDryRun: true,
            ),
            handler: static fn(array $input, ExecutionContext $context): OperationResult => new OperationResult(
                data: ['ok' => true],
                dryRun: $context->dryRun,
            ),
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: $policy,
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );

        $actor = $this->createActor('agent:reviewer', ActorType::Agent, ['entity.update']);

        $bus->execute(new OperationRequest(
            operation: 'entity.update',
            input: ['id' => 'node:1', 'title' => 'Live'],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: 'corr-live-ctx',
                dryRun: false,
            ),
        ));

        $bus->execute(new OperationRequest(
            operation: 'entity.update',
            input: ['id' => 'node:1', 'title' => 'Dry'],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: 'corr-dry-ctx',
                dryRun: true,
            ),
        ));

        self::assertCount(2, $policy->calls);
        self::assertSame($actor, $policy->calls[0]['actor']);
        self::assertSame('entity.update', $policy->calls[0]['operation']);
        self::assertSame(['entity.update'], $policy->calls[0]['requiredPermissions']);
        self::assertSame([
            'input' => ['id' => 'node:1', 'title' => 'Live'],
            'dryRun' => false,
            'correlationId' => 'corr-live-ctx',
        ], $policy->calls[0]['context']);

        self::assertSame($actor, $policy->calls[1]['actor']);
        self::assertSame('entity.update', $policy->calls[1]['operation']);
        self::assertSame(['entity.update'], $policy->calls[1]['requiredPermissions']);
        self::assertSame([
            'input' => ['id' => 'node:1', 'title' => 'Dry'],
            'dryRun' => true,
            'correlationId' => 'corr-dry-ctx',
        ], $policy->calls[1]['context']);
    }

    public function testAuthorizationDeniedBlocksValidationAndHandlerAndEmitsFailedAuditRecord(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $validatorCalled = false;
        $handlerCalled = false;

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.delete',
                description: 'Delete entity',
                inputSchema: ['type' => 'object', 'required' => ['id']],
                outputSchema: ['type' => 'object'],
                requiredPermissions: ['entity.delete'],
                mutatesState: true,
                supportsDryRun: false,
            ),
            handler: static function () use (&$handlerCalled): OperationResult {
                $handlerCalled = true;

                return new OperationResult();
            },
        );

        $denyingPolicy = new readonly class implements PolicyEnforcerInterface {
            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
            }
        };

        $spyValidator = new readonly class (static function () use (&$validatorCalled): void {
            $validatorCalled = true;
        }) implements SchemaValidatorInterface {
            /**
             * @param Closure(): void $onValidate
             */
            public function __construct(private Closure $onValidate) {}

            public function validate(array $data, array $jsonSchema): ValidationResult
            {
                ($this->onValidate)();

                return ValidationResult::valid();
            }
        };

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: $denyingPolicy,
            schemaValidator: $spyValidator,
            auditLogger: $auditLogger,
        );

        try {
            // Even with dryRun: true (unsupported) and missing required input, policy MUST run first.
            $bus->execute(new OperationRequest(
                operation: 'entity.delete',
                input: [],
                context: new ExecutionContext(
                    actor: $this->createActor('agent:limited', ActorType::Agent),
                    correlationId: 'corr-denied',
                    dryRun: true,
                ),
            ));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException $e) {
            self::assertSame('agent:limited', $e->actorId());
            self::assertSame('entity.delete', $e->operation());
            self::assertSame(['entity.delete'], $e->requiredPermissions());
        }

        self::assertFalse($validatorCalled);
        self::assertFalse($handlerCalled);
        self::assertCount(1, $auditLogger->all());

        $record = $auditLogger->last();
        self::assertNotNull($record);
        self::assertFalse($record->success);
        self::assertTrue($record->dryRun);
        self::assertSame('agent:limited', $record->actorId);
        self::assertSame('entity.delete', $record->operation);
        self::assertSame('corr-denied', $record->correlationId);
        self::assertSame('authorization', $record->metadata['stage'] ?? null);
        self::assertSame(AuthorizationException::class, $record->metadata['exception'] ?? null);
    }

    public function testInvalidInputFailsJsonSchemaValidationWithAccurateNestedPathsAndNeverInvokesHandler(): void
    {
        $handlerCalled = false;
        $auditLogger = new InMemoryAuditLogger();

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'batch.import',
                description: 'Import batch items',
                inputSchema: [
                    'type' => 'object',
                    'required' => ['items'],
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'items' => [
                                'type' => 'object',
                                'required' => ['name'],
                                'properties' => [
                                    'name' => ['type' => 'string', 'minLength' => 2],
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                outputSchema: ['type' => 'object'],
            ),
            handler: static function () use (&$handlerCalled): OperationResult {
                $handlerCalled = true;

                return new OperationResult();
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
        );

        try {
            $bus->execute(new OperationRequest(
                operation: 'batch.import',
                input: [
                    'items' => [
                        ['name' => 'A'],
                        [],
                    ],
                ],
                context: new ExecutionContext(
                    actor: $this->createActor('user:1'),
                    correlationId: 'corr-invalid',
                ),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $errorsByPath = $e->validationResult()->errorsByPath();
            self::assertArrayHasKey('/items/0/name', $errorsByPath);
            self::assertArrayHasKey('/items/1/name', $errorsByPath);
            self::assertSame('minLength', $e->errors()[0]->keyword);
            self::assertSame('required', $e->errors()[1]->keyword);
        }

        self::assertFalse($handlerCalled);
    }

    public function testDryRunOnNonSupportingOperationThrowsValidationExceptionBeforeValidationAndHandler(): void
    {
        $validatorCalled = false;
        $handlerCalled = false;

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'cache.clear',
                description: 'Clear caches',
                inputSchema: ['type' => 'object', 'required' => ['scope']],
                outputSchema: ['type' => 'object'],
                supportsDryRun: false,
            ),
            handler: static function () use (&$handlerCalled): OperationResult {
                $handlerCalled = true;

                return new OperationResult();
            },
        );

        $spyValidator = new readonly class (static function () use (&$validatorCalled): void {
            $validatorCalled = true;
        }) implements SchemaValidatorInterface {
            /**
             * @param Closure(): void $onValidate
             */
            public function __construct(private Closure $onValidate) {}

            public function validate(array $data, array $jsonSchema): ValidationResult
            {
                ($this->onValidate)();

                return ValidationResult::valid();
            }
        };

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: $spyValidator,
            auditLogger: new NullAuditLogger(),
        );

        try {
            $bus->execute(new OperationRequest(
                operation: 'cache.clear',
                input: [],
                context: new ExecutionContext(
                    actor: $this->createActor('user:1'),
                    correlationId: 'corr-dryrun-unsupported',
                    dryRun: true,
                ),
            ));
            self::fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('does not support dry-run', $e->getMessage());
            self::assertCount(1, $e->errors());
            self::assertSame('dryRun', $e->errors()[0]->keyword);
        }

        self::assertFalse($validatorCalled);
        self::assertFalse($handlerCalled);
    }

    public function testDryRunNeverPollutesIdempotencyStoreAndLogsDryRunTrue(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $idempotencyStore = new InMemoryIdempotencyStore();
        $executions = 0;

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.update',
                description: 'Update entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
                supportsDryRun: true,
            ),
            handler: static function (array $input, ExecutionContext $context) use (&$executions): OperationResult {
                ++$executions;

                return new OperationResult(
                    data: ['run' => $executions, 'dryRun' => $context->dryRun],
                    dryRun: $context->dryRun,
                    target: 'node:7',
                );
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: $idempotencyStore,
        );

        $actor = $this->createActor('agent:planner', ActorType::Agent);

        // 1. Dry-run with an idempotency key must NOT store anything.
        $dryResult = $bus->execute(new OperationRequest(
            operation: 'entity.update',
            input: [],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: 'corr-dry',
                dryRun: true,
                idempotencyKey: 'shared-key',
            ),
        ));

        self::assertSame(1, $executions);
        self::assertTrue($dryResult->dryRun);
        self::assertNull($idempotencyStore->get('agent:planner', 'entity.update', 'shared-key'));

        // 2. Subsequent live call with the SAME idempotency key MUST execute freshly and cache live result.
        $liveResult = $bus->execute(new OperationRequest(
            operation: 'entity.update',
            input: [],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: 'corr-live',
                dryRun: false,
                idempotencyKey: 'shared-key',
            ),
        ));

        self::assertSame(2, $executions);
        self::assertFalse($liveResult->dryRun);
        self::assertSame($liveResult, $idempotencyStore->get('agent:planner', 'entity.update', 'shared-key'));

        // 3. Another dry-run with the SAME key MUST NOT return the cached live result.
        $secondDryResult = $bus->execute(new OperationRequest(
            operation: 'entity.update',
            input: [],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: 'corr-dry-2',
                dryRun: true,
                idempotencyKey: 'shared-key',
            ),
        ));

        self::assertSame(3, $executions);
        self::assertTrue($secondDryResult->dryRun);

        $records = $auditLogger->all();
        self::assertCount(3, $records);
        self::assertTrue($records[0]->dryRun);
        self::assertTrue($records[0]->success);
        self::assertFalse($records[1]->dryRun);
        self::assertTrue($records[2]->dryRun);
    }

    public function testIdempotencyDeduplicatesRetriesAndScopesByActorAndOperation(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $idempotencyStore = new InMemoryIdempotencyStore();
        $opACount = 0;
        $opBCount = 0;

        $opA = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.create',
                description: 'Create entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
            ),
            handler: static function () use (&$opACount): OperationResult {
                ++$opACount;

                return new OperationResult(data: ['op' => 'A', 'call' => $opACount], target: 'node:' . $opACount);
            },
        );

        $opB = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.publish',
                description: 'Publish entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
            ),
            handler: static function () use (&$opBCount): OperationResult {
                ++$opBCount;

                return new OperationResult(data: ['op' => 'B', 'call' => $opBCount], target: 'pub:' . $opBCount);
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$opA, $opB]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: $idempotencyStore,
        );

        $actor1 = $this->createActor('user:1');
        $actor2 = $this->createActor('user:2');

        // First call executes opA.
        $first = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [],
            context: new ExecutionContext($actor1, 'corr-1', idempotencyKey: 'retry-key'),
        ));

        // Retry with same actor, same operation, same key returns cached result without executing side effects.
        $retry = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [],
            context: new ExecutionContext($actor1, 'corr-2', idempotencyKey: 'retry-key'),
        ));

        self::assertSame(1, $opACount);
        self::assertSame($first, $retry);

        // Same key + same operation + DIFFERENT actor executes freshly.
        $differentActor = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [],
            context: new ExecutionContext($actor2, 'corr-3', idempotencyKey: 'retry-key'),
        ));

        self::assertSame(2, $opACount);
        self::assertSame(['op' => 'A', 'call' => 2], $differentActor->data);

        // Same key + same actor + DIFFERENT operation executes freshly.
        $differentOp = $bus->execute(new OperationRequest(
            operation: 'entity.publish',
            input: [],
            context: new ExecutionContext($actor1, 'corr-4', idempotencyKey: 'retry-key'),
        ));

        self::assertSame(1, $opBCount);
        self::assertSame(['op' => 'B', 'call' => 1], $differentOp->data);

        $records = $auditLogger->all();
        self::assertCount(4, $records);
        self::assertSame(['replayed' => false, 'idempotency_key' => 'retry-key'], $records[0]->metadata);
        self::assertSame(['replayed' => true, 'idempotency_key' => 'retry-key'], $records[1]->metadata);
        self::assertArrayNotHasKey('idempotencyKey', $records[1]->metadata);
        self::assertSame(['replayed' => false, 'idempotency_key' => 'retry-key'], $records[2]->metadata);
        self::assertSame(['replayed' => false, 'idempotency_key' => 'retry-key'], $records[3]->metadata);
    }

    public function testHandlerExceptionRecordsFailedAuditEntryBeforeRethrowingAndDoesNotCacheIdempotency(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $idempotencyStore = new InMemoryIdempotencyStore();
        $attempts = 0;

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.flaky',
                description: 'Fails on first attempt',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
            ),
            handler: static function () use (&$attempts): OperationResult {
                ++$attempts;

                if ($attempts === 1) {
                    throw new RuntimeException('Downstream storage unavailable.');
                }

                return new OperationResult(data: ['attempt' => $attempts], target: 'node:99');
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: $idempotencyStore,
        );

        $actor = $this->createActor('user:1');

        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.flaky',
                input: [],
                context: new ExecutionContext($actor, 'corr-fail', idempotencyKey: 'flaky-key'),
            ));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('Downstream storage unavailable.', $e->getMessage());
        }

        self::assertCount(1, $auditLogger->all());
        $failedRecord = $auditLogger->last();
        self::assertNotNull($failedRecord);
        self::assertFalse($failedRecord->success);
        self::assertSame('entity.flaky', $failedRecord->operation);
        self::assertSame('corr-fail', $failedRecord->correlationId);
        self::assertSame('execution', $failedRecord->metadata['stage'] ?? null);
        self::assertSame(RuntimeException::class, $failedRecord->metadata['exception'] ?? null);
        self::assertSame('Downstream storage unavailable.', $failedRecord->metadata['error'] ?? null);
        self::assertNull($idempotencyStore->get('user:1', 'entity.flaky', 'flaky-key'));

        // Retry after failure must succeed because failure was not cached.
        $recovered = $bus->execute(new OperationRequest(
            operation: 'entity.flaky',
            input: [],
            context: new ExecutionContext($actor, 'corr-retry', idempotencyKey: 'flaky-key'),
        ));

        self::assertSame(['attempt' => 2], $recovered->data);
        self::assertCount(2, $auditLogger->all());
        self::assertTrue($auditLogger->last()?->success);
    }

    public function testUnknownOperationThrowsOperationNotFoundException(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $bus = new OperationBus(
            registry: new OperationRegistry(),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
        );

        $this->expectException(OperationNotFoundException::class);
        $this->expectExceptionMessage('Operation "does.not.exist" is not registered.');

        $bus->execute(new OperationRequest(
            operation: 'does.not.exist',
            input: [],
            context: new ExecutionContext($this->createActor('user:1'), 'corr-missing'),
        ));
    }

    public function testInMemoryIdempotencyStoreAvoidsDelimiterCollisionsAndAuditLoggerClears(): void
    {
        $store = new InMemoryIdempotencyStore();
        $resultA = new OperationResult(data: ['source' => 'A']);
        $resultB = new OperationResult(data: ['source' => 'B']);

        $store->put('a:b', 'c', 'd', $resultA);
        $store->put('a', 'b:c', 'd', $resultB);

        self::assertSame($resultA, $store->get('a:b', 'c', 'd'));
        self::assertSame($resultB, $store->get('a', 'b:c', 'd'));
        self::assertNull($store->get('a', 'b', 'c:d'));

        $auditLogger = new InMemoryAuditLogger();
        self::assertNull($auditLogger->last());
        self::assertSame([], $auditLogger->all());

        $bus = new OperationBus(
            registry: new OperationRegistry([
                $this->createOperation(
                    new OperationMetadata('ping', 'Ping', ['type' => 'object'], ['type' => 'object'], mutatesState: true),
                    static fn(): OperationResult => new OperationResult(data: ['pong' => true]),
                ),
            ]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
        );

        $bus->execute(new OperationRequest('ping', [], new ExecutionContext($this->createActor('u1'), 'c1')));
        self::assertCount(1, $auditLogger->all());
        $auditLogger->clear();
        self::assertSame([], $auditLogger->all());
        self::assertNull($auditLogger->last());
    }

    public function testReadOnlyOperationsSkipAuditOnSuccessByDefaultButStillAuditDenialsAndFailures(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $readExecutions = 0;

        $readOp = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.get',
                description: 'Read an entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                requiredPermissions: ['entity.read'],
                mutatesState: false,
            ),
            handler: static function () use (&$readExecutions): OperationResult {
                ++$readExecutions;

                return new OperationResult(data: ['id' => 'node:1', 'call' => $readExecutions], target: 'node:1');
            },
        );

        $failingReadOp = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.broken_read',
                description: 'Failing read operation',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: false,
            ),
            handler: static function (): OperationResult {
                throw new RuntimeException('storage read failed');
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$readOp, $failingReadOp]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: new InMemoryIdempotencyStore(),
        );

        $actor = $this->createActor('anonymous', ActorType::Human);

        // 1. Successful read + replayed read with default auditReadOperations: false -> 0 audit records.
        $first = $bus->execute(new OperationRequest(
            operation: 'entity.get',
            input: [],
            context: new ExecutionContext($actor, 'corr-read-1', idempotencyKey: 'read-idem-1'),
        ));
        $replayed = $bus->execute(new OperationRequest(
            operation: 'entity.get',
            input: [],
            context: new ExecutionContext($actor, 'corr-read-2', idempotencyKey: 'read-idem-1'),
        ));

        self::assertSame(1, $readExecutions);
        self::assertSame($first, $replayed);
        self::assertCount(0, $auditLogger->all());

        // 2. Handler exception on read-only operation -> 1 failed audit record.
        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.broken_read',
                input: [],
                context: new ExecutionContext($actor, 'corr-read-fail'),
            ));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('storage read failed', $e->getMessage());
        }

        self::assertCount(1, $auditLogger->all());
        $failedRead = $auditLogger->last();
        self::assertNotNull($failedRead);
        self::assertFalse($failedRead->success);
        self::assertSame('entity.broken_read', $failedRead->operation);
        self::assertSame('execution', $failedRead->metadata['stage'] ?? null);

        // 3. AuthorizationException on read-only operation -> still emits failed audit record.
        $deniedAuditLogger = new InMemoryAuditLogger();
        $denyingBus = new OperationBus(
            registry: new OperationRegistry([$readOp]),
            policyEnforcer: new readonly class implements PolicyEnforcerInterface {
                public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
                {
                    throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                }
            },
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $deniedAuditLogger,
        );

        try {
            $denyingBus->execute(new OperationRequest(
                operation: 'entity.get',
                input: [],
                context: new ExecutionContext($actor, 'corr-read-denied'),
            ));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
        }

        self::assertCount(1, $deniedAuditLogger->all());
        $deniedRecord = $deniedAuditLogger->last();
        self::assertNotNull($deniedRecord);
        self::assertFalse($deniedRecord->success);
        self::assertSame('entity.get', $deniedRecord->operation);
        self::assertSame('authorization', $deniedRecord->metadata['stage'] ?? null);
    }

    public function testAuditReadOperationsTrueAuditsSuccessfulAndReplayedReadOnlyExecutions(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $readOp = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.list',
                description: 'List entities',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: false,
            ),
            handler: static fn(): OperationResult => new OperationResult(data: ['items' => []]),
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$readOp]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: new InMemoryIdempotencyStore(),
            auditReadOperations: true,
        );

        $actor = $this->createActor('user:compliance');

        $bus->execute(new OperationRequest(
            operation: 'entity.list',
            input: [],
            context: new ExecutionContext($actor, 'corr-opt-in-1', idempotencyKey: 'list-key'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'entity.list',
            input: [],
            context: new ExecutionContext($actor, 'corr-opt-in-2', idempotencyKey: 'list-key'),
        ));

        $records = $auditLogger->all();
        self::assertCount(2, $records);
        self::assertTrue($records[0]->success);
        self::assertSame('entity.list', $records[0]->operation);
        self::assertSame(['replayed' => false, 'idempotency_key' => 'list-key'], $records[0]->metadata);
        self::assertTrue($records[1]->success);
        self::assertSame('entity.list', $records[1]->operation);
        self::assertSame(['replayed' => true, 'idempotency_key' => 'list-key'], $records[1]->metadata);
    }

    public function testMutatingOperationsAlwaysEmitAuditRecordsAcrossAllOutcomesWithDefaultSetting(): void
    {
        $auditLogger = new InMemoryAuditLogger();

        $writeOp = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.update',
                description: 'Update entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                requiredPermissions: ['entity.update'],
                mutatesState: true,
                supportsDryRun: true,
            ),
            handler: static function (array $input, ExecutionContext $ctx): OperationResult {
                if (($input['fail'] ?? false) === true) {
                    throw new RuntimeException('write failed');
                }

                return new OperationResult(data: ['ok' => true], dryRun: $ctx->dryRun, target: 'node:1');
            },
        );

        $policy = new class implements PolicyEnforcerInterface {
            public bool $denyNext = false;

            public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
            {
                if ($this->denyNext) {
                    throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                }
            }
        };

        $bus = new OperationBus(
            registry: new OperationRegistry([$writeOp]),
            policyEnforcer: $policy,
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: new InMemoryIdempotencyStore(),
        );

        $actor = $this->createActor('user:editor');

        // 1. Live mutation
        $bus->execute(new OperationRequest('entity.update', [], new ExecutionContext($actor, 'c-live', idempotencyKey: 'k-mut')));
        // 2. Replayed mutation
        $bus->execute(new OperationRequest('entity.update', [], new ExecutionContext($actor, 'c-replay', idempotencyKey: 'k-mut')));
        // 3. Dry-run mutation
        $bus->execute(new OperationRequest('entity.update', [], new ExecutionContext($actor, 'c-dry', dryRun: true)));
        // 4. Denied mutation
        $policy->denyNext = true;

        try {
            $bus->execute(new OperationRequest('entity.update', [], new ExecutionContext($actor, 'c-denied')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
        }

        $policy->denyNext = false;
        // 5. Failed mutation
        try {
            $bus->execute(new OperationRequest('entity.update', ['fail' => true], new ExecutionContext($actor, 'c-fail')));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
        }

        $records = $auditLogger->all();
        self::assertCount(5, $records);
        self::assertTrue($records[0]->success);
        self::assertFalse($records[0]->dryRun);
        self::assertSame(['replayed' => false, 'idempotency_key' => 'k-mut'], $records[0]->metadata);
        self::assertTrue($records[1]->success);
        self::assertSame(['replayed' => true, 'idempotency_key' => 'k-mut'], $records[1]->metadata);
        self::assertTrue($records[2]->success);
        self::assertTrue($records[2]->dryRun);
        self::assertFalse($records[3]->success);
        self::assertSame('authorization', $records[3]->metadata['stage']);
        self::assertFalse($records[4]->success);
        self::assertSame('execution', $records[4]->metadata['stage']);
    }

    /**
     * @param Closure(array<string, mixed>, ExecutionContext): OperationResult $handler
     */
    private function createOperation(OperationMetadata $metadata, Closure $handler): OperationInterface
    {
        return new readonly class ($metadata, $handler) implements OperationInterface {
            /**
             * @param Closure(array<string, mixed>, ExecutionContext): OperationResult $handler
             */
            public function __construct(
                private OperationMetadata $metadata,
                private Closure $handler,
            ) {}

            public function metadata(): OperationMetadata
            {
                return $this->metadata;
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return ($this->handler)($input, $context);
            }
        };
    }

    /**
     * @param list<string> $scopes
     */
    private function createActor(
        string $id,
        ActorType $type = ActorType::Human,
        array $scopes = [],
        ?string $onBehalfOf = null,
        ?string $sessionId = null,
    ): ActorInterface {
        return new readonly class ($id, $type, $scopes, $onBehalfOf, $sessionId) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private ActorType $type,
                private array $scopes,
                private ?string $onBehalfOf,
                private ?string $sessionId,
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
                return $this->onBehalfOf;
            }

            public function sessionId(): ?string
            {
                return $this->sessionId;
            }
        };
    }

    private function createFixedClock(DateTimeImmutable $fixed): ClockInterface
    {
        return new readonly class ($fixed) implements ClockInterface {
            public function __construct(private DateTimeImmutable $fixed) {}

            public function now(): DateTimeImmutable
            {
                return $this->fixed;
            }
        };
    }

    public function testOperationBusScopesAmbientLogContextAcrossNestedExecutionsAndExceptions(): void
    {
        $logContext = new AmbientLogContextStore();
        $logContext->set('transport', 'http');

        $capturedOuter = null;
        $capturedInner = null;
        $capturedAfterInner = null;

        $registry = new OperationRegistry();
        $bus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            logContext: $logContext,
        );

        $registry->register($this->createOperation(
            metadata: new OperationMetadata(
                name: 'inner.op',
                description: 'Inner op',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
            ),
            handler: static function () use ($logContext, &$capturedInner): OperationResult {
                $capturedInner = $logContext->all();

                return new OperationResult();
            },
        ));

        $registry->register($this->createOperation(
            metadata: new OperationMetadata(
                name: 'outer.op',
                description: 'Outer op',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
            ),
            handler: function () use ($bus, $logContext, &$capturedOuter, &$capturedAfterInner): OperationResult {
                $capturedOuter = $logContext->all();

                $bus->execute(new OperationRequest(
                    operation: 'inner.op',
                    input: [],
                    context: new ExecutionContext(
                        actor: $this->createActor('agent:inner', ActorType::Agent),
                        correlationId: 'corr-inner',
                    ),
                ));

                $capturedAfterInner = $logContext->all();

                return new OperationResult();
            },
        ));

        $registry->register($this->createOperation(
            metadata: new OperationMetadata(
                name: 'failing.op',
                description: 'Failing op',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
            ),
            handler: static function (): OperationResult {
                throw new RuntimeException('fail-context');
            },
        ));

        $bus->execute(new OperationRequest(
            operation: 'outer.op',
            input: [],
            context: new ExecutionContext(
                actor: $this->createActor('user:outer', ActorType::Human),
                correlationId: 'corr-outer',
            ),
        ));

        self::assertSame([
            'transport' => 'http',
            'correlation_id' => 'corr-outer',
            'operation' => 'outer.op',
            'actor_id' => 'user:outer',
            'actor_type' => 'human',
        ], $capturedOuter);

        self::assertSame([
            'transport' => 'http',
            'correlation_id' => 'corr-inner',
            'operation' => 'inner.op',
            'actor_id' => 'agent:inner',
            'actor_type' => 'agent',
        ], $capturedInner);

        self::assertSame($capturedOuter, $capturedAfterInner);
        self::assertSame(['transport' => 'http'], $logContext->all());

        $failingContext = new AmbientLogContextStore();
        $failingContext->set('transport', 'mcp');
        $failingBus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            logContext: $failingContext,
        );

        try {
            $failingBus->execute(new OperationRequest(
                operation: 'failing.op',
                input: [],
                context: new ExecutionContext(
                    actor: $this->createActor('user:fail', ActorType::Human),
                    correlationId: 'corr-fail',
                ),
            ));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
            // Expected
        }

        self::assertSame(['transport' => 'mcp'], $failingContext->all());
    }

    public function testOperationBusLogsUnexpectedExceptionsAtErrorAndExpectedRejectionsAtDebug(): void
    {
        $recordingLogger = new class extends AbstractLogger {
            /** @var list<array{channel: string, level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'channel' => OperationBus::LOG_CHANNEL,
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };

        $loggerFactory = new class ($recordingLogger) implements LoggerChannelFactoryInterface {
            /** @var list<string> */
            public array $requestedChannels = [];

            public function __construct(
                private readonly LoggerInterface $logger,
            ) {}

            public function channel(string $channel): LoggerInterface
            {
                $this->requestedChannels[] = $channel;

                return $this->logger;
            }
        };

        $logContext = new AmbientLogContextStore();
        $idempotencyStore = new InMemoryIdempotencyStore();

        $ops = [
            $this->createOperation(
                metadata: new OperationMetadata(
                    name: 'op.runtime_error',
                    description: 'Throws RuntimeException',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    supportsDryRun: true,
                ),
                handler: static function (): OperationResult {
                    throw new RuntimeException('db crashed');
                },
            ),
            $this->createOperation(
                metadata: new OperationMetadata(
                    name: 'op.step6_auth',
                    description: 'Throws AuthorizationException in step 6',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                ),
                handler: static function (array $input, ExecutionContext $ctx): OperationResult {
                    throw AuthorizationException::denied($ctx->actor->id(), 'op.step6_auth', ['special.perm']);
                },
            ),
            $this->createOperation(
                metadata: new OperationMetadata(
                    name: 'op.step6_validation',
                    description: 'Throws ValidationException in step 6',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                ),
                handler: static function (): OperationResult {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError('/name', 'Invalid name', 'format'),
                    ]));
                },
            ),
            $this->createOperation(
                metadata: new OperationMetadata(
                    name: 'op.no_dry_run',
                    description: 'Rejects dryRun',
                    inputSchema: ['type' => 'object', 'required' => ['title'], 'properties' => ['title' => ['type' => 'string']]],
                    outputSchema: ['type' => 'object'],
                    supportsDryRun: false,
                ),
                handler: static fn(): OperationResult => new OperationResult(data: ['ok' => true]),
            ),
        ];

        $bus = new OperationBus(
            registry: new OperationRegistry($ops),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            idempotencyStore: $idempotencyStore,
            loggerFactory: $loggerFactory,
            logContext: $logContext,
        );

        $actor = $this->createActor('user:1');

        // 1. Unexpected step-6 RuntimeException -> error
        try {
            $bus->execute(new OperationRequest('op.runtime_error', [], new ExecutionContext($actor, 'c-1', dryRun: true)));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
        }

        // 2. Step-6 AuthorizationException -> debug (never error)
        try {
            $bus->execute(new OperationRequest('op.step6_auth', [], new ExecutionContext($actor, 'c-2')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
        }

        // 3. Step-6 ValidationException -> debug (never error)
        try {
            $bus->execute(new OperationRequest('op.step6_validation', [], new ExecutionContext($actor, 'c-3')));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
        }

        // 4. Step-3 unsupported dryRun -> debug
        try {
            $bus->execute(new OperationRequest('op.no_dry_run', ['title' => 'Hi'], new ExecutionContext($actor, 'c-4', dryRun: true)));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
        }

        // 5. Step-4 schema validation -> debug
        try {
            $bus->execute(new OperationRequest('op.no_dry_run', [], new ExecutionContext($actor, 'c-5')));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
        }

        // 6. Step-5 idempotency replay -> debug
        $bus->execute(new OperationRequest('op.no_dry_run', ['title' => 'Hi'], new ExecutionContext($actor, 'c-6', idempotencyKey: 'idem-1')));
        $bus->execute(new OperationRequest('op.no_dry_run', ['title' => 'Hi'], new ExecutionContext($actor, 'c-7', idempotencyKey: 'idem-1')));

        self::assertCount(6, $recordingLogger->records);

        self::assertSame(LogLevel::ERROR, $recordingLogger->records[0]['level']);
        self::assertSame('Operation "{operation}" failed with unhandled exception.', $recordingLogger->records[0]['message']);
        self::assertSame(['operation', 'exception', 'dry_run'], array_keys($recordingLogger->records[0]['context']));
        self::assertSame('op.runtime_error', $recordingLogger->records[0]['context']['operation']);
        self::assertInstanceOf(RuntimeException::class, $recordingLogger->records[0]['context']['exception']);
        self::assertTrue($recordingLogger->records[0]['context']['dry_run']);

        self::assertSame(LogLevel::DEBUG, $recordingLogger->records[1]['level']);
        self::assertSame('Operation "{operation}" rejected during execution.', $recordingLogger->records[1]['message']);
        self::assertSame([
            'operation' => 'op.step6_auth',
            'exception' => AuthorizationException::class,
            'dry_run' => false,
        ], $recordingLogger->records[1]['context']);

        self::assertSame(LogLevel::DEBUG, $recordingLogger->records[2]['level']);
        self::assertSame('Operation "{operation}" rejected during execution.', $recordingLogger->records[2]['message']);
        self::assertSame([
            'operation' => 'op.step6_validation',
            'exception' => ValidationException::class,
            'dry_run' => false,
        ], $recordingLogger->records[2]['context']);

        self::assertSame(LogLevel::DEBUG, $recordingLogger->records[3]['level']);
        self::assertSame('Operation "{operation}" rejected unsupported dry-run execution.', $recordingLogger->records[3]['message']);
        self::assertSame([
            'operation' => 'op.no_dry_run',
            'dry_run' => true,
        ], $recordingLogger->records[3]['context']);

        self::assertSame(LogLevel::DEBUG, $recordingLogger->records[4]['level']);
        self::assertSame('Operation "{operation}" input validation rejected.', $recordingLogger->records[4]['message']);
        self::assertSame([
            'operation' => 'op.no_dry_run',
            'dry_run' => false,
            'error_count' => 1,
        ], $recordingLogger->records[4]['context']);

        self::assertSame(LogLevel::DEBUG, $recordingLogger->records[5]['level']);
        self::assertSame('Operation "{operation}" replayed from idempotency store.', $recordingLogger->records[5]['message']);
        self::assertSame([
            'operation' => 'op.no_dry_run',
            'idempotency_key' => 'idem-1',
        ], $recordingLogger->records[5]['context']);

        self::assertSame(['core', 'core', 'core', 'core', 'core', 'core'], $loggerFactory->requestedChannels);

        // 7. Step-2 AuthorizationException -> debug; unexpected Step-2 RuntimeException -> error
        $step2Logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $step2Factory = new readonly class ($step2Logger) implements LoggerChannelFactoryInterface {
            public function __construct(private LoggerInterface $logger) {}

            public function channel(string $channel): LoggerInterface
            {
                return $this->logger;
            }
        };

        $denyingBus = new OperationBus(
            registry: new OperationRegistry([$ops[0]]),
            policyEnforcer: new readonly class implements PolicyEnforcerInterface {
                public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
                {
                    throw AuthorizationException::denied($actor->id(), $operation, $requiredPermissions);
                }
            },
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            loggerFactory: $step2Factory,
        );

        try {
            $denyingBus->execute(new OperationRequest('op.runtime_error', [], new ExecutionContext($actor, 'c-auth')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
        }

        $crashingPolicyBus = new OperationBus(
            registry: new OperationRegistry([$ops[0]]),
            policyEnforcer: new readonly class implements PolicyEnforcerInterface {
                public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
                {
                    throw new RuntimeException('policy backend down');
                }
            },
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            loggerFactory: $step2Factory,
        );

        try {
            $crashingPolicyBus->execute(new OperationRequest('op.runtime_error', [], new ExecutionContext($actor, 'c-pol')));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
        }

        self::assertCount(2, $step2Logger->records);
        self::assertSame(LogLevel::DEBUG, $step2Logger->records[0]['level']);
        self::assertSame('Operation "{operation}" authorization rejected.', $step2Logger->records[0]['message']);
        self::assertSame([
            'operation' => 'op.runtime_error',
            'exception' => AuthorizationException::class,
            'dry_run' => false,
        ], $step2Logger->records[0]['context']);
        self::assertSame(LogLevel::ERROR, $step2Logger->records[1]['level']);
        self::assertSame('Operation "{operation}" policy enforcement failed with unhandled exception.', $step2Logger->records[1]['message']);
        self::assertSame(['operation', 'exception', 'dry_run'], array_keys($step2Logger->records[1]['context']));
        self::assertSame('op.runtime_error', $step2Logger->records[1]['context']['operation']);
        self::assertInstanceOf(RuntimeException::class, $step2Logger->records[1]['context']['exception']);
        self::assertFalse($step2Logger->records[1]['context']['dry_run']);

        // 8. Verify null loggerFactory handles step-6 rejection and step-2 policy crash safely without NPE
        $noLoggerBus = new OperationBus(
            registry: new OperationRegistry([$ops[1], $ops[2]]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        try {
            $noLoggerBus->execute(new OperationRequest('op.step6_auth', [], new ExecutionContext($actor, 'c-nolog-1')));
            self::fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
        }

        try {
            $noLoggerBus->execute(new OperationRequest('op.step6_validation', [], new ExecutionContext($actor, 'c-nolog-2')));
            self::fail('Expected ValidationException.');
        } catch (ValidationException) {
        }

        $noLoggerCrashingPolicyBus = new OperationBus(
            registry: new OperationRegistry([$ops[0]]),
            policyEnforcer: new readonly class implements PolicyEnforcerInterface {
                public function assertAllowed(ActorInterface $actor, string $operation, array $requiredPermissions, array $context = []): void
                {
                    throw new RuntimeException('policy crash without logger');
                }
            },
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        try {
            $noLoggerCrashingPolicyBus->execute(new OperationRequest('op.runtime_error', [], new ExecutionContext($actor, 'c-nolog-3')));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
        }
    }

    public function testClientErrorExceptionsLogAtDebugWithCategoryWhileUnexpectedExceptionsLogAtError(): void
    {
        $recordingLogger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };

        $loggerFactory = new readonly class ($recordingLogger) implements LoggerChannelFactoryInterface {
            public function __construct(private LoggerInterface $logger) {}

            public function channel(string $channel): LoggerInterface
            {
                return $this->logger;
            }
        };

        $auditLogger = new InMemoryAuditLogger();
        $operations = [];

        foreach (DomainErrorCategory::cases() as $category) {
            $operations[] = $this->createOperation(
                metadata: new OperationMetadata(
                    name: 'domain.' . $category->value,
                    description: 'Throws client error for ' . $category->value,
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    supportsDryRun: true,
                ),
                handler: static function () use ($category): OperationResult {
                    throw new class ($category) extends RuntimeException implements ClientErrorExceptionInterface {
                        public function __construct(private readonly DomainErrorCategory $category)
                        {
                            parent::__construct('Domain client rejection: ' . $category->value);
                        }

                        public function errorCategory(): DomainErrorCategory
                        {
                            return $this->category;
                        }
                    };
                },
            );
        }

        $operations[] = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'infra.crash',
                description: 'Throws unexpected RuntimeException',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
            ),
            handler: static function (): OperationResult {
                throw new RuntimeException('unexpected infrastructure failure');
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry($operations),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            loggerFactory: $loggerFactory,
        );

        $actor = $this->createActor('anonymous', ActorType::Human);

        foreach (DomainErrorCategory::cases() as $index => $category) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'domain.' . $category->value,
                    input: [],
                    context: new ExecutionContext($actor, 'corr-' . $category->value, dryRun: $index === 0),
                ));
                self::fail('Expected ClientErrorExceptionInterface for ' . $category->value);
            } catch (ClientErrorExceptionInterface $e) {
                self::assertSame($category, $e->errorCategory());
                self::assertSame('Domain client rejection: ' . $category->value, $e->getMessage());
            }
        }

        // Verify none of the 4 client errors logged at ERROR; all 4 logged at DEBUG with error_category.
        self::assertCount(4, $recordingLogger->records);

        foreach (DomainErrorCategory::cases() as $index => $category) {
            $log = $recordingLogger->records[$index];
            self::assertSame(LogLevel::DEBUG, $log['level']);
            self::assertSame('Operation "{operation}" rejected during execution.', $log['message']);
            self::assertSame('domain.' . $category->value, $log['context']['operation']);
            self::assertIsString($log['context']['exception']);
            self::assertSame($index === 0, $log['context']['dry_run']);
            self::assertSame($category->value, $log['context']['error_category']);
        }

        // Verify AuditRecord failure logging still ran for every rejected client error.
        self::assertCount(4, $auditLogger->all());

        foreach (DomainErrorCategory::cases() as $index => $category) {
            $audit = $auditLogger->all()[$index];
            self::assertFalse($audit->success);
            self::assertSame('domain.' . $category->value, $audit->operation);
            self::assertSame('execution', $audit->metadata['stage'] ?? null);
            self::assertSame('Domain client rejection: ' . $category->value, $audit->metadata['error'] ?? null);
        }

        // Verify uncategorized RuntimeException still logs at ERROR with the Throwable instance.
        try {
            $bus->execute(new OperationRequest(
                operation: 'infra.crash',
                input: [],
                context: new ExecutionContext($actor, 'corr-crash'),
            ));
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            self::assertSame('unexpected infrastructure failure', $e->getMessage());
        }

        self::assertCount(5, $recordingLogger->records);
        $errorLog = $recordingLogger->records[4];
        self::assertSame(LogLevel::ERROR, $errorLog['level']);
        self::assertSame('Operation "{operation}" failed with unhandled exception.', $errorLog['message']);
        self::assertSame(['operation', 'exception', 'dry_run'], array_keys($errorLog['context']));
        self::assertSame('infra.crash', $errorLog['context']['operation']);
        self::assertInstanceOf(RuntimeException::class, $errorLog['context']['exception']);
        self::assertFalse($errorLog['context']['dry_run']);

        // Verify null loggerFactory handles ClientErrorExceptionInterface safely without NPE.
        $noLoggerBus = new OperationBus(
            registry: new OperationRegistry([$operations[0]]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
        );

        try {
            $noLoggerBus->execute(new OperationRequest('domain.not_found', [], new ExecutionContext($actor, 'corr-nolog')));
            self::fail('Expected ClientErrorExceptionInterface.');
        } catch (ClientErrorExceptionInterface $e) {
            self::assertSame(DomainErrorCategory::NotFound, $e->errorCategory());
        }
    }

    public function testIdempotencyReplaysIdenticalCanonicalInputRegardlessOfAssociativeKeyOrder(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $idempotencyStore = new InMemoryIdempotencyStore();
        $invocations = 0;

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.create',
                description: 'Create entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
            ),
            handler: static function (array $input) use (&$invocations): OperationResult {
                ++$invocations;

                return new OperationResult(data: ['call' => $invocations, 'input' => $input], target: 'node:' . $invocations);
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: $idempotencyStore,
        );

        $actor = $this->createActor('agent:writer', ActorType::Agent);

        $first = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'b' => 2,
                'a' => 1,
                'meta' => ['z' => true, 'y' => null, 'x' => ['k2' => 'v2', 'k1' => 'v1']],
                'items' => [
                    ['second' => 'b', 'first' => 'a'],
                    ['count' => 1],
                ],
            ],
            context: new ExecutionContext($actor, 'corr-1', idempotencyKey: 'canon-key'),
        ));

        // Same canonical payload with reordered associative keys (top-level, nested, and inside list items) + stdClass object.
        $nestedObj = new stdClass();
        $nestedObj->k1 = 'v1';
        $nestedObj->k2 = 'v2';

        $replayed = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'items' => [
                    ['first' => 'a', 'second' => 'b'],
                    ['count' => 1],
                ],
                'a' => 1,
                'meta' => ['x' => $nestedObj, 'y' => null, 'z' => true],
                'b' => 2,
            ],
            context: new ExecutionContext($actor, 'corr-2', idempotencyKey: 'canon-key'),
        ));

        self::assertSame(1, $invocations);
        self::assertSame($first, $replayed);

        $records = $auditLogger->all();
        self::assertCount(2, $records);
        self::assertFalse($records[0]->metadata['replayed']);
        self::assertTrue($records[1]->metadata['replayed']);
    }

    public function testIdempotencyRejectsMismatchedInputWithoutExecutingHandlerOrOverwritingStoredResult(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $idempotencyStore = new InMemoryIdempotencyStore();
        $recordingLogger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $loggerFactory = new readonly class ($recordingLogger) implements LoggerChannelFactoryInterface {
            public function __construct(private LoggerInterface $logger) {}

            public function channel(string $channel): LoggerInterface
            {
                return $this->logger;
            }
        };

        $invocations = 0;

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.create',
                description: 'Create entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
            ),
            handler: static function (array $input) use (&$invocations): OperationResult {
                ++$invocations;

                return new OperationResult(data: ['call' => $invocations, 'title' => $input['title'] ?? null]);
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: $idempotencyStore,
            loggerFactory: $loggerFactory,
        );

        $actor = $this->createActor('agent:writer', ActorType::Agent);
        $originalInput = [
            'title' => 'Original',
            'tags' => ['alpha', 'beta'],
            'count' => 1,
            'empty' => [],
        ];

        $first = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: $originalInput,
            context: new ExecutionContext($actor, 'corr-orig', idempotencyKey: 'idem-conflict'),
        ));

        self::assertSame(1, $invocations);

        $conflictingPayloads = [
            'different scalar value' => ['title' => 'Changed', 'tags' => ['alpha', 'beta'], 'count' => 1, 'empty' => []],
            'different list order' => ['title' => 'Original', 'tags' => ['beta', 'alpha'], 'count' => 1, 'empty' => []],
            'float vs int' => ['title' => 'Original', 'tags' => ['alpha', 'beta'], 'count' => 1.0, 'empty' => []],
            'string vs int' => ['title' => 'Original', 'tags' => ['alpha', 'beta'], 'count' => '1', 'empty' => []],
            'empty object vs empty list' => ['title' => 'Original', 'tags' => ['alpha', 'beta'], 'count' => 1, 'empty' => new stdClass()],
            'out-of-order int map vs list' => ['title' => 'Original', 'tags' => [1 => 'beta', 0 => 'alpha'], 'count' => 1, 'empty' => []],
        ];

        foreach ($conflictingPayloads as $label => $badInput) {
            try {
                $bus->execute(new OperationRequest(
                    operation: 'entity.create',
                    input: $badInput,
                    context: new ExecutionContext($actor, 'corr-bad-' . $label, idempotencyKey: 'idem-conflict'),
                ));
                self::fail('Expected IdempotencyConflictException for case: ' . $label);
            } catch (IdempotencyConflictException $e) {
                self::assertSame('entity.create', $e->operation());
                self::assertSame('idem-conflict', $e->idempotencyKey());
                self::assertSame('idempotencyKey', $e->errors()[0]->keyword);
            }
        }

        // Handler was never called again during any conflicting replay attempt.
        self::assertSame(1, $invocations);

        // Conflicts logged at debug (never error).
        self::assertCount(count($conflictingPayloads), $recordingLogger->records);

        foreach ($recordingLogger->records as $logRecord) {
            self::assertSame(LogLevel::DEBUG, $logRecord['level']);
            self::assertSame('Operation "{operation}" rejected due to idempotency key input mismatch.', $logRecord['message']);
            self::assertSame([
                'operation' => 'entity.create',
                'idempotency_key' => 'idem-conflict',
            ], $logRecord['context']);
        }

        // Original cached result was not overwritten and still replays cleanly for the original input.
        $replayed = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: $originalInput,
            context: new ExecutionContext($actor, 'corr-replay', idempotencyKey: 'idem-conflict'),
        ));

        self::assertSame(1, $invocations);
        self::assertSame($first, $replayed);
    }

    public function testIdempotencyRejectsNonJsonSerializableInputBeforeCallingStoreOrHandler(): void
    {
        $handlerCalled = false;

        $spyStore = new class implements IdempotencyStoreInterface {
            public bool $called = false;

            public function get(string $actorId, string $operation, string $key, ?string $inputHash = null): ?OperationResult
            {
                $this->called = true;

                return null;
            }

            public function put(
                string $actorId,
                string $operation,
                string $key,
                OperationResult $result,
                ?string $inputHash = null,
            ): void {
                $this->called = true;
            }
        };

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'entity.create',
                description: 'Create entity',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
            ),
            handler: static function () use (&$handlerCalled): OperationResult {
                $handlerCalled = true;

                return new OperationResult();
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new InMemoryAuditLogger(),
            idempotencyStore: $spyStore,
        );

        try {
            $bus->execute(new OperationRequest(
                operation: 'entity.create',
                input: ['invalid' => NAN],
                context: new ExecutionContext($this->createActor('user:1'), 'corr-nan', idempotencyKey: 'key-nan'),
            ));
            self::fail('Expected ValidationException for NAN input.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('idempotency hashing', $e->getMessage());
        }

        self::assertFalse($spyStore->called);
        self::assertFalse($handlerCalled);
    }

    public function testSupportsIdempotencyReplayFalseNeverInvokesIdempotencyStore(): void
    {
        $auditLogger = new InMemoryAuditLogger();
        $invocations = 0;

        $forbiddingStore = new readonly class implements IdempotencyStoreInterface {
            public function get(string $actorId, string $operation, string $key, ?string $inputHash = null): ?OperationResult
            {
                throw new RuntimeException('IdempotencyStoreInterface::get() must not be called when supportsIdempotencyReplay is false.');
            }

            public function put(
                string $actorId,
                string $operation,
                string $key,
                OperationResult $result,
                ?string $inputHash = null,
            ): void {
                throw new RuntimeException('IdempotencyStoreInterface::put() must not be called when supportsIdempotencyReplay is false.');
            }
        };

        $operation = $this->createOperation(
            metadata: new OperationMetadata(
                name: 'agent_token.create',
                description: 'Create one-time plaintext token',
                inputSchema: ['type' => 'object'],
                outputSchema: ['type' => 'object'],
                mutatesState: true,
                supportsProposals: false,
                supportsIdempotencyReplay: false,
            ),
            handler: static function () use (&$invocations): OperationResult {
                ++$invocations;

                return new OperationResult(data: ['token' => 'secret-' . $invocations]);
            },
        );

        $bus = new OperationBus(
            registry: new OperationRegistry([$operation]),
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: $auditLogger,
            idempotencyStore: $forbiddingStore,
        );

        $actor = $this->createActor('user:admin');

        $first = $bus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: ['name' => 'ci'],
            context: new ExecutionContext($actor, 'corr-1', idempotencyKey: 'token-key'),
        ));

        $second = $bus->execute(new OperationRequest(
            operation: 'agent_token.create',
            input: ['name' => 'ci'],
            context: new ExecutionContext($actor, 'corr-2', idempotencyKey: 'token-key'),
        ));

        self::assertSame(2, $invocations);
        self::assertSame(['token' => 'secret-1'], $first->data);
        self::assertSame(['token' => 'secret-2'], $second->data);
        self::assertCount(2, $auditLogger->all());
        self::assertFalse($auditLogger->all()[0]->metadata['replayed']);
        self::assertFalse($auditLogger->all()[1]->metadata['replayed']);
    }
}
