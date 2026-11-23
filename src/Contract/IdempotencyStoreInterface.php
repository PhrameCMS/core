<?php

declare(strict_types=1);

namespace Phrame\Core\Contract;

use Phrame\Core\Operation\OperationResult;

interface IdempotencyStoreInterface
{
    public function get(string $actorId, string $operation, string $key): ?OperationResult;

    public function put(string $actorId, string $operation, string $key, OperationResult $result): void;
}
