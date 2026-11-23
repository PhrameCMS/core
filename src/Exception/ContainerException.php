<?php

declare(strict_types=1);

namespace Phrame\Core\Exception;

use Psr\Container\ContainerExceptionInterface;

class ContainerException extends CoreException implements ContainerExceptionInterface {}
