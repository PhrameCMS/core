<?php

declare(strict_types=1);

namespace PhrameCms\Core\Operation;

use PhrameCms\Core\Contract\IdempotencyStoreInterface;

final class InMemoryIdempotencyStore implements IdempotencyStoreInterface
{
    /** @var array<string, array<string, array<string, OperationResult>>> */
    private array $entries = [];

    public function get(string $actorId, string $operation, string $key): ?OperationResult
    {
        return $this->entries[$actorId][$operation][$key] ?? null;
    }

    public function put(string $actorId, string $operation, string $key, OperationResult $result): void
    {
        $this->entries[$actorId][$operation][$key] = $result;
    }
}
