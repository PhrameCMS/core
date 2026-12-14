<?php

declare(strict_types=1);

namespace PhrameCms\Core\Operation;

use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Exception\IdempotencyConflictException;

final class InMemoryIdempotencyStore implements IdempotencyStoreInterface
{
    /** @var array<string, array<string, array<string, array{result: OperationResult, inputHash: ?string}>>> */
    private array $entries = [];

    public function get(string $actorId, string $operation, string $key, ?string $inputHash = null): ?OperationResult
    {
        $entry = $this->entries[$actorId][$operation][$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($inputHash !== null && ($entry['inputHash'] === null || !hash_equals($entry['inputHash'], $inputHash))) {
            throw IdempotencyConflictException::forKey($operation, $key);
        }

        return $entry['result'];
    }

    public function put(
        string $actorId,
        string $operation,
        string $key,
        OperationResult $result,
        ?string $inputHash = null,
    ): void {
        $existing = $this->entries[$actorId][$operation][$key] ?? null;

        if ($existing !== null && ($existing['inputHash'] !== null || $inputHash !== null)) {
            if ($existing['inputHash'] === null || $inputHash === null || !hash_equals($existing['inputHash'], $inputHash)) {
                throw IdempotencyConflictException::forKey($operation, $key);
            }

            return;
        }

        $this->entries[$actorId][$operation][$key] = [
            'result' => $result,
            'inputHash' => $inputHash,
        ];
    }
}
