<?php

declare(strict_types=1);

namespace Phrame\Core\Contract;

use Phrame\Core\Audit\AuditRecord;

interface AuditLoggerInterface
{
    public function record(AuditRecord $record): void;
}
