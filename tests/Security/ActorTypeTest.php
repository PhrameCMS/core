<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Security;

use PhrameCms\Core\Security\ActorType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActorTypeTest extends TestCase
{
    public function testEnumCasesAndBackedValues(): void
    {
        self::assertSame('human', ActorType::Human->value);
        self::assertSame('agent', ActorType::Agent->value);
        self::assertSame('system', ActorType::System->value);
        self::assertCount(3, ActorType::cases());
    }

    public function testBackedEnumLookup(): void
    {
        self::assertSame(ActorType::Human, ActorType::from('human'));
        self::assertSame(ActorType::Agent, ActorType::from('agent'));
        self::assertSame(ActorType::System, ActorType::from('system'));
    }

    #[DataProvider('unknownActorTypeProvider')]
    public function testTryFromReturnsNullForUnknownValues(string $value): void
    {
        self::assertNull(ActorType::tryFrom($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownActorTypeProvider(): iterable
    {
        yield 'anonymous' => ['anonymous'];
        yield 'uppercase' => ['HUMAN'];
        yield 'empty' => [''];
    }
}
