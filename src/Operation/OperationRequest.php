<?php

declare(strict_types=1);

namespace PhrameCms\Core\Operation;

final readonly class OperationRequest
{
    /**
     * @param array<string, mixed> $input
     */
    public function __construct(
        public string $operation,
        public array $input,
        public ExecutionContext $context,
    ) {}
}
