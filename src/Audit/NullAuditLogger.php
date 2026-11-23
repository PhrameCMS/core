<?php

declare(strict_types=1);

namespace Phrame\Core\Audit;

use Phrame\Core\Contract\AuditLoggerInterface;

final readonly class NullAuditLogger implements AuditLoggerInterface
{
    public function record(AuditRecord $record): void {}
}
