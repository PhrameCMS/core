<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;

interface OperationInterface
{
    public function metadata(): OperationMetadata;

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult;
}
