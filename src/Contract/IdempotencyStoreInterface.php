<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Operation\OperationResult;

interface IdempotencyStoreInterface
{
    public function get(string $actorId, string $operation, string $key): ?OperationResult;

    public function put(string $actorId, string $operation, string $key, OperationResult $result): void;
}
