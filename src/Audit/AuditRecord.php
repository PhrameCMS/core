<?php

declare(strict_types=1);

namespace PhrameCms\Core\Audit;

use DateTimeImmutable;
use PhrameCms\Core\Security\ActorType;

final readonly class AuditRecord
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $occurredAt,
        public string $actorId,
        public ActorType $actorType,
        public ?string $onBehalfOf,
        public ?string $sessionId,
        public string $operation,
        public ?string $target,
        public bool $dryRun,
        public bool $success,
        public ?string $beforeHash = null,
        public ?string $afterHash = null,
        public ?string $correlationId = null,
        public array $metadata = [],
    ) {}
}
