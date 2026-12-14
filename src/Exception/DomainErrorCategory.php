<?php

declare(strict_types=1);

namespace PhrameCms\Core\Exception;

enum DomainErrorCategory: string
{
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case InvalidInput = 'invalid_input';
    case InvalidState = 'invalid_state';
}
