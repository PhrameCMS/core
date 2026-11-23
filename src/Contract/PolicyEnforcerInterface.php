<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Exception\AuthorizationException;

interface PolicyEnforcerInterface
{
    /**
     * @param list<string> $requiredPermissions
     * @param array<string, mixed> $context
     *
     * @throws AuthorizationException
     */
    public function assertAllowed(
        ActorInterface $actor,
        string $operation,
        array $requiredPermissions,
        array $context = [],
    ): void;
}
