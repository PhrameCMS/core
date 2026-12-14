<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Exception\DomainErrorCategory;
use Throwable;

/**
 * Marker interface for expected domain/client rejections (e.g. 404 Not Found, 409 Conflict,
 * invalid input, or invalid workflow state) that `OperationBus` should log at `debug` level
 * rather than `error` level.
 */
interface ClientErrorExceptionInterface extends Throwable
{
    public function errorCategory(): DomainErrorCategory;
}
