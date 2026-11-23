<?php

declare(strict_types=1);

namespace PhrameCms\Core\Security;

enum ActorType: string
{
    case Human = 'human';
    case Agent = 'agent';
    case System = 'system';
}
