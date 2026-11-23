<?php

declare(strict_types=1);

namespace PhrameCms\Core\Security;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;

/**
 * Non-production development/testing fallback policy enforcer that permits all operations.
 *
 * Wired by Kernel ONLY when `phramecms/user` is not installed. NEVER use in production.
 */
final readonly class AllowAllPolicyEnforcer implements PolicyEnforcerInterface
{
    public function assertAllowed(
        ActorInterface $actor,
        string $operation,
        array $requiredPermissions,
        array $context = [],
    ): void {}
}
