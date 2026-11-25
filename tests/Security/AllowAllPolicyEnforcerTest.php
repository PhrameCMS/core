<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Security;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationVisibilityEnforcerInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllowAllPolicyEnforcerTest extends TestCase
{
    public function testImplementsOperationVisibilityEnforcerInterface(): void
    {
        $enforcer = new AllowAllPolicyEnforcer();

        self::assertInstanceOf(PolicyEnforcerInterface::class, $enforcer);
        self::assertInstanceOf(OperationVisibilityEnforcerInterface::class, $enforcer);
    }

    /**
     * @param list<string> $actorScopes
     * @param list<string> $requiredPermissions
     * @param list<string> $discoveryPermissionPatterns
     */
    #[DataProvider('discoveryScenarioProvider')]
    public function testCanDiscoverReturnsTrueForAnyActorAndMetadata(
        ActorType $actorType,
        array $actorScopes,
        array $requiredPermissions,
        array $discoveryPermissionPatterns,
    ): void {
        $enforcer = new AllowAllPolicyEnforcer();
        $actor = $this->createActor('actor:1', $actorType, $actorScopes);
        $metadata = new OperationMetadata(
            name: 'config.set',
            description: 'Update configuration item',
            inputSchema: ['type' => 'object'],
            outputSchema: ['type' => 'object'],
            requiredPermissions: $requiredPermissions,
            mutatesState: true,
            supportsDryRun: true,
            discoveryPermissionPatterns: $discoveryPermissionPatterns,
        );

        self::assertTrue($enforcer->canDiscover($actor, $metadata));
        $enforcer->assertAllowed($actor, $metadata->name, $metadata->requiredPermissions);
    }

    /**
     * @return iterable<string, array{ActorType, list<string>, list<string>, list<string>}>
     */
    public static function discoveryScenarioProvider(): iterable
    {
        yield 'zero-scope agent with no restrictions' => [
            ActorType::Agent,
            [],
            [],
            [],
        ];

        yield 'zero-scope agent with required permissions' => [
            ActorType::Agent,
            [],
            ['admin.access', 'config.write'],
            [],
        ];

        yield 'read-only agent with discovery permission patterns' => [
            ActorType::Agent,
            ['config.read'],
            [],
            ['config.write', 'config.*.write'],
        ];

        yield 'human with both required permissions and discovery patterns' => [
            ActorType::Human,
            ['entity.content.article.read'],
            ['entity.access'],
            ['entity.*.*.delete', 'entity.*.*.publish'],
        ];

        yield 'system actor with wildcard scope' => [
            ActorType::System,
            ['*'],
            ['system.admin'],
            ['config.*'],
        ];
    }

    /**
     * @param list<string> $scopes
     */
    private function createActor(string $id, ActorType $type, array $scopes): ActorInterface
    {
        return new readonly class ($id, $type, $scopes) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private ActorType $type,
                private array $scopes,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return $this->type;
            }

            public function scopes(): array
            {
                return $this->scopes;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
    }
}
