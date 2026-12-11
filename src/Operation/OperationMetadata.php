<?php

declare(strict_types=1);

namespace PhrameCms\Core\Operation;

final readonly class OperationMetadata
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $outputSchema
     * @param list<string> $requiredPermissions
     * @param list<string> $discoveryPermissionPatterns
     * @param bool $supportsProposals Whether the operation may be staged as a persisted change proposal.
     *                                Set to false for operations carrying plaintext secrets or credentials
     *                                that must not be persisted or exposed via proposal surfaces.
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema,
        public array $outputSchema,
        public array $requiredPermissions = [],
        public bool $mutatesState = false,
        public bool $supportsDryRun = false,
        public array $discoveryPermissionPatterns = [],
        public bool $supportsProposals = true,
    ) {}
}
