<?php

declare(strict_types=1);

namespace PhrameCms\Core\Operation;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Contract\ActorInterface;

final readonly class ExecutionContext
{
    public function __construct(
        public ActorInterface $actor,
        public string $correlationId,
        public bool $dryRun = false,
        public ?string $idempotencyKey = null,
        public DateTimeImmutable $timestamp = new DateTimeImmutable('now', new DateTimeZone('UTC')),
    ) {}
}
