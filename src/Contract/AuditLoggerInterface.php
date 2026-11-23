<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Audit\AuditRecord;

interface AuditLoggerInterface
{
    public function record(AuditRecord $record): void;
}
