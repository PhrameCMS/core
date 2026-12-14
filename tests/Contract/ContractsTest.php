<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Contract;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\AuditLoggerInterface;
use PhrameCms\Core\Contract\ClientErrorExceptionInterface;
use PhrameCms\Core\Contract\ContainerAlterModuleInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\DisplayableInterface;
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\OperationVisibilityEnforcerInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Throwable;

final class ContractsTest extends TestCase
{
    public function testAllPublicContractInterfacesExist(): void
    {
        foreach ([
            ModuleInterface::class,
            ContainerAlterModuleInterface::class,
            ContainerBuilderInterface::class,
            TaggedContainerInterface::class,
            ActorInterface::class,
            DisplayableInterface::class,
            EventSubscriberInterface::class,
            PolicyEnforcerInterface::class,
            OperationVisibilityEnforcerInterface::class,
            AuditLoggerInterface::class,
            ClientErrorExceptionInterface::class,
            OperationInterface::class,
            SchemaValidatorInterface::class,
            IdempotencyStoreInterface::class,
            LoggerChannelFactoryInterface::class,
            LogContextStoreInterface::class,
        ] as $interface) {
            self::assertTrue(interface_exists($interface), $interface . ' should exist.');
        }
    }

    public function testTaggedContainerExtendsPsr11ContainerInterface(): void
    {
        $reflection = new ReflectionClass(TaggedContainerInterface::class);

        self::assertTrue($reflection->isSubclassOf(ContainerInterface::class));
    }

    public function testEventSubscriberServiceTagConstant(): void
    {
        self::assertSame('phrame.event_subscriber', EventSubscriberInterface::SERVICE_TAG);
    }

    public function testOperationVisibilityEnforcerExtendsPolicyEnforcerInterface(): void
    {
        $reflection = new ReflectionClass(OperationVisibilityEnforcerInterface::class);

        self::assertTrue($reflection->isSubclassOf(PolicyEnforcerInterface::class));
        self::assertTrue($reflection->hasMethod('canDiscover'));
    }

    public function testLoggerChannelFactoryConstants(): void
    {
        self::assertSame('app', LoggerChannelFactoryInterface::DEFAULT_CHANNEL);
        self::assertSame('/\A[a-z][a-z0-9_.-]{0,63}\z/', LoggerChannelFactoryInterface::CHANNEL_NAME_PATTERN);
    }

    public function testContainerAlterModuleExtendsModuleInterfaceAndPriorityConstants(): void
    {
        $reflection = new ReflectionClass(ContainerAlterModuleInterface::class);

        self::assertTrue($reflection->isSubclassOf(ModuleInterface::class));
        self::assertTrue($reflection->hasMethod('alter'));

        self::assertSame(-1000, ContainerBuilderInterface::PRIORITY_FALLBACK);
        self::assertSame(0, ContainerBuilderInterface::PRIORITY_DEFAULT);
        self::assertSame(100, ContainerBuilderInterface::PRIORITY_OVERRIDE);
    }

    public function testClientErrorExceptionInterfaceExtendsThrowable(): void
    {
        $reflection = new ReflectionClass(ClientErrorExceptionInterface::class);

        self::assertTrue($reflection->isSubclassOf(Throwable::class));
        self::assertTrue($reflection->hasMethod('errorCategory'));
    }
}
