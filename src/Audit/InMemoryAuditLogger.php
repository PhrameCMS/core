<?php

declare(strict_types=1);

namespace PhrameCms\Core\Audit;

use PhrameCms\Core\Contract\AuditLoggerInterface;

final class InMemoryAuditLogger implements AuditLoggerInterface
{
    /** @var list<AuditRecord> */
    private array $records = [];

    public function record(AuditRecord $record): void
    {
        $this->records[] = $record;
    }

    /**
     * @return list<AuditRecord>
     */
    public function all(): array
    {
        return $this->records;
    }

    public function last(): ?AuditRecord
    {
        if ($this->records === []) {
            return null;
        }

        return $this->records[array_key_last($this->records)];
    }

    public function clear(): void
    {
        $this->records = [];
    }
}
