<?php

declare(strict_types=1);

namespace PhrameCms\Core\Operation;

use PhrameCms\Core\Audit\AuditRecord;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class OperationBus
{
    public const string LOG_CHANNEL = 'core';

    public function __construct(
        private OperationRegistry $registry,
        private PolicyEnforcerInterface $policyEnforcer,
        private SchemaValidatorInterface $schemaValidator,
        private AuditLoggerInterface $auditLogger,
        private IdempotencyStoreInterface $idempotencyStore = new InMemoryIdempotencyStore(),
        private ClockInterface $clock = new SystemClock(),
        private ?LoggerChannelFactoryInterface $loggerFactory = null,
        private ?LogContextStoreInterface $logContext = null,
    ) {}

    /**
     * Executes an operation through the deterministic 8-step AI-first pipeline:
     * 1. Resolve operation from OperationRegistry
     * 2. Enforce policy via PolicyEnforcerInterface
     * 3. Reject dryRun: true if !$metadata->supportsDryRun
     * 4. Validate input against inputSchema via SchemaValidatorInterface
     * 5. Check IdempotencyStoreInterface (live requests with idempotencyKey only)
     * 6. Execute operation handler
     * 7. Store idempotent result if applicable
     * 8. Emit AuditRecord via AuditLoggerInterface
     *
     * @throws OperationNotFoundException
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws Throwable
     */
    public function execute(OperationRequest $request): OperationResult
    {
        $context = $request->context;

        // 1. Resolve operation from OperationRegistry
        $operation = $this->registry->get($request->operation);
        $metadata = $operation->metadata();

        $run = fn(): OperationResult => $this->executeResolved($operation, $metadata, $request);

        if ($this->logContext === null) {
            return $run();
        }

        return $this->logContext->with([
            'correlation_id' => $context->correlationId,
            'operation' => $metadata->name,
            'actor_id' => $context->actor->id(),
            'actor_type' => $context->actor->type()->value,
        ], $run);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws Throwable
     */
    private function executeResolved(
        OperationInterface $operation,
        OperationMetadata $metadata,
        OperationRequest $request,
    ): OperationResult {
        $context = $request->context;

        // 2. Enforce policy via PolicyEnforcerInterface (always runs before validation/execution)
        try {
            $this->policyEnforcer->assertAllowed(
                actor: $context->actor,
                operation: $metadata->name,
                requiredPermissions: $metadata->requiredPermissions,
                context: [
                    'input' => $request->input,
                    'dryRun' => $context->dryRun,
                    'correlationId' => $context->correlationId,
                ],
            );
        } catch (Throwable $e) {
            $this->auditLogger->record($this->createAuditRecord(
                context: $context,
                operation: $metadata->name,
                success: false,
                result: null,
                metadata: [
                    'stage' => 'authorization',
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ],
            ));

            if ($e instanceof AuthorizationException) {
                $this->coreLogger()?->debug('Operation "{operation}" authorization rejected.', [
                    'operation' => $metadata->name,
                    'exception' => $e::class,
                    'dry_run' => $context->dryRun,
                ]);
            } else {
                $this->coreLogger()?->error('Operation "{operation}" policy enforcement failed with unhandled exception.', [
                    'operation' => $metadata->name,
                    'exception' => $e,
                    'dry_run' => $context->dryRun,
                ]);
            }

            throw $e;
        }

        // 3. Reject dryRun: true if !$metadata->supportsDryRun
        if ($context->dryRun && !$metadata->supportsDryRun) {
            $message = sprintf('Operation "%s" does not support dry-run execution.', $metadata->name);

            $this->coreLogger()?->debug('Operation "{operation}" rejected unsupported dry-run execution.', [
                'operation' => $metadata->name,
                'dry_run' => true,
            ]);

            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError(
                        path: '',
                        message: $message,
                        keyword: 'dryRun',
                    ),
                ]),
                $message,
            );
        }

        // 4. Validate input against inputSchema via SchemaValidatorInterface
        $validationResult = $this->schemaValidator->validate($request->input, $metadata->inputSchema);

        if (!$validationResult->isValid()) {
            $this->coreLogger()?->debug('Operation "{operation}" input validation rejected.', [
                'operation' => $metadata->name,
                'dry_run' => $context->dryRun,
                'error_count' => count($validationResult->errors),
            ]);

            throw ValidationException::fromResult($validationResult);
        }

        // 5. Check IdempotencyStoreInterface if idempotencyKey !== null and !dryRun
        $idempotencyKey = !$context->dryRun ? $context->idempotencyKey : null;

        if ($idempotencyKey !== null) {
            $cached = $this->idempotencyStore->get(
                $context->actor->id(),
                $metadata->name,
                $idempotencyKey,
            );

            if ($cached !== null) {
                $this->coreLogger()?->debug('Operation "{operation}" replayed from idempotency store.', [
                    'operation' => $metadata->name,
                    'idempotency_key' => $idempotencyKey,
                ]);

                $this->auditLogger->record($this->createAuditRecord(
                    context: $context,
                    operation: $metadata->name,
                    success: true,
                    result: $cached,
                    metadata: [
                        'replayed' => true,
                        'idempotency_key' => $idempotencyKey,
                    ],
                ));

                return $cached;
            }
        }

        // 6. Execute operation handler
        try {
            $result = $operation->execute($request->input, $context);
        } catch (Throwable $e) {
            $this->auditLogger->record($this->createAuditRecord(
                context: $context,
                operation: $metadata->name,
                success: false,
                result: null,
                metadata: [
                    'stage' => 'execution',
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ],
            ));

            if ($e instanceof AuthorizationException || $e instanceof ValidationException) {
                $this->coreLogger()?->debug('Operation "{operation}" rejected during execution.', [
                    'operation' => $metadata->name,
                    'exception' => $e::class,
                    'dry_run' => $context->dryRun,
                ]);
            } else {
                $this->coreLogger()?->error('Operation "{operation}" failed with unhandled exception.', [
                    'operation' => $metadata->name,
                    'exception' => $e,
                    'dry_run' => $context->dryRun,
                ]);
            }

            throw $e;
        }

        // 7. Store idempotent result if applicable
        if ($idempotencyKey !== null) {
            $this->idempotencyStore->put(
                $context->actor->id(),
                $metadata->name,
                $idempotencyKey,
                $result,
            );
        }

        // 8. Emit AuditRecord via AuditLoggerInterface
        $auditMetadata = ['replayed' => false];

        if ($context->idempotencyKey !== null) {
            $auditMetadata['idempotency_key'] = $context->idempotencyKey;
        }

        $this->auditLogger->record($this->createAuditRecord(
            context: $context,
            operation: $metadata->name,
            success: true,
            result: $result,
            metadata: $auditMetadata,
        ));

        return $result;
    }

    private function coreLogger(): ?LoggerInterface
    {
        return $this->loggerFactory?->channel(self::LOG_CHANNEL);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function createAuditRecord(
        ExecutionContext $context,
        string $operation,
        bool $success,
        ?OperationResult $result,
        array $metadata = [],
    ): AuditRecord {
        return new AuditRecord(
            id: self::generateAuditId(),
            occurredAt: $this->clock->now(),
            actorId: $context->actor->id(),
            actorType: $context->actor->type(),
            onBehalfOf: $context->actor->onBehalfOf(),
            sessionId: $context->actor->sessionId(),
            operation: $operation,
            target: $result?->target,
            dryRun: $context->dryRun,
            success: $success,
            beforeHash: $result?->beforeHash,
            afterHash: $result?->afterHash,
            correlationId: $context->correlationId,
            metadata: $metadata,
        );
    }

    private static function generateAuditId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
