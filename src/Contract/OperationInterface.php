<?php

declare(strict_types=1);

namespace Phrame\Core\Contract;

use Phrame\Core\Operation\ExecutionContext;
use Phrame\Core\Operation\OperationMetadata;
use Phrame\Core\Operation\OperationResult;

interface OperationInterface
{
    public function metadata(): OperationMetadata;

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult;
}
