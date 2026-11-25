<?php

declare(strict_types=1);

namespace PhrameCms\Core\Security;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationVisibilityEnforcerInterface;
use PhrameCms\Core\Operation\OperationMetadata;

/**
 * Non-production development/testing fallback policy enforcer that permits all operations.
 *
 * Wired by Kernel ONLY when `phramecms/user` is not installed. NEVER use in production.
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
