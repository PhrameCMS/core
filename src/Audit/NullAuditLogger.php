<?php

declare(strict_types=1);

namespace PhrameCms\Core\Audit;

use PhrameCms\Core\Contract\AuditLoggerInterface;

final readonly class NullAuditLogger implements AuditLoggerInterface
{
    public function record(AuditRecord $record): void {}
}
