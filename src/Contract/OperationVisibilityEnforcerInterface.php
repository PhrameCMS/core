<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Operation\OperationMetadata;

/**
 * Opt-in extension of PolicyEnforcerInterface supporting operation discovery/visibility checks.
 *
 * Discovery semantics:
 * - {@see OperationMetadata::$requiredPermissions} uses AND semantics.
 * - {@see OperationMetadata::$discoveryPermissionPatterns} uses OR semantics when non-empty:
 *   the actor must satisfy all requiredPermissions AND hold at least one permission matching
 *   at least one pattern in discoveryPermissionPatterns.
 * - When both lists are empty, the operation is discoverable by any actor permitted by the policy enforcer.
 */
interface OperationVisibilityEnforcerInterface extends PolicyEnforcerInterface
{
    public function canDiscover(ActorInterface $actor, OperationMetadata $metadata): bool;
}
