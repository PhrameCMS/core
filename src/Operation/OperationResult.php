<?php

declare(strict_types=1);

namespace PhrameCms\Core\Operation;

final readonly class OperationResult
{
    /**
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed>|null $diff
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public array $data = [],
        public bool $dryRun = false,
        public ?array $diff = null,
        public ?string $target = null,
        public ?string $beforeHash = null,
        public ?string $afterHash = null,
        public array $meta = [],
    ) {}
}
