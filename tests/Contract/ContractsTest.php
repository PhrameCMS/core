<?php

declare(strict_types=1);

namespace Phrame\Core\Tests\Contract;

use Phrame\Core\Contract\ActorInterface;
use Phrame\Core\Contract\AuditLoggerInterface;
use Phrame\Core\Contract\ClockInterface;
use Phrame\Core\Contract\ContainerBuilderInterface;
use Phrame\Core\Contract\IdempotencyStoreInterface;
use Phrame\Core\Contract\ModuleInterface;
use Phrame\Core\Contract\OperationInterface;
use Phrame\Core\Contract\PolicyEnforcerInterface;
use Phrame\Core\Contract\SchemaValidatorInterface;
use Phrame\Core\Contract\TaggedContainerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;

final class ContractsTest extends TestCase
{
    public function testAllPublicContractInterfacesExist(): void
    {
        foreach ([
            ModuleInterface::class,
            ContainerBuilderInterface::class,
            TaggedContainerInterface::class,
            ActorInterface::class,
            PolicyEnforcerInterface::class,
            AuditLoggerInterface::class,
            OperationInterface::class,
            SchemaValidatorInterface::class,
            IdempotencyStoreInterface::class,
            ClockInterface::class,
        ] as $interface) {
            self::assertTrue(interface_exists($interface), $interface . ' should exist.');
        }
    }

    public function testTaggedContainerExtendsPsr11ContainerInterface(): void
    {
        $reflection = new ReflectionClass(TaggedContainerInterface::class);

        self::assertTrue($reflection->isSubclassOf(ContainerInterface::class));
    }
}
