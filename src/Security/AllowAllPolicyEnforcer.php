<?php

declare(strict_types=1);

namespace PhrameCms\Core\Security;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationVisibilityEnforcerInterface;
use PhrameCms\Core\Operation\OperationMetadata;

/**
 * Non-production development/testing policy enforcer that permits all operations.
 *
 * Not wired by Kernel by default; register explicitly in dev/test containers only. NEVER use in production.
 */
final readonly class AllowAllPolicyEnforcer implements OperationVisibilityEnforcerInterface
{
    public function assertAllowed(
        ActorInterface $actor,
        string $operation,
        array $requiredPermissions,
        array $context = [],
    ): void {}

    public function canDiscover(ActorInterface $actor, OperationMetadata $metadata): bool
    {
        return true;
    }
}
