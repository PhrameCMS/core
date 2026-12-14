<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Operation\OperationResult;

interface IdempotencyStoreInterface
{
    /**
     * Retrieves a cached operation result for the given `(actorId, operation, key)` tuple.
     *
     * When `$inputHash` is non-null and a cached entry exists, implementations MUST verify
     * that the stored input hash matches `$inputHash` and throw `IdempotencyConflictException`
     * on mismatch (or when the stored entry has no input hash).
     *
     * @throws IdempotencyConflictException When the key exists with a different input hash
     */
    public function get(string $actorId, string $operation, string $key, ?string $inputHash = null): ?OperationResult;

    /**
     * Stores an operation result for the given `(actorId, operation, key)` tuple and optional canonical `$inputHash`.
     *
     * When an entry already exists for the tuple and either side specifies a non-null hash that does not match
     * the other, implementations MUST reject with `IdempotencyConflictException` without overwriting the stored result.
     *
     * @throws IdempotencyConflictException When the key already exists with a different input hash
     */
    public function put(
        string $actorId,
        string $operation,
        string $key,
        OperationResult $result,
        ?string $inputHash = null,
    ): void;
}
