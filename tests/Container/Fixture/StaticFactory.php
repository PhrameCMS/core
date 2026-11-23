<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

use Psr\Container\ContainerInterface;
use stdClass;

final class StaticFactory
{
    public static function create(ContainerInterface $container): stdClass
    {
        $object = new stdClass();
        $object->hasSample = $container->has('sample');

        return $object;
    }
}
