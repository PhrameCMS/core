<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Security\ActorType;

interface ActorInterface
{
    public function id(): string;

    public function type(): ActorType;

    /**
     * @return list<string>
     */
    public function scopes(): array;

    public function onBehalfOf(): ?string;

    public function sessionId(): ?string;
}
