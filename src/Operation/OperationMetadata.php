<?php

declare(strict_types=1);

namespace Phrame\Core\Operation;

final readonly class OperationMetadata
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $outputSchema
     * @param list<string> $requiredPermissions
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema,
        public array $outputSchema,
        public array $requiredPermissions = [],
        public bool $mutatesState = false,
        public bool $supportsDryRun = false,
    ) {}
}
