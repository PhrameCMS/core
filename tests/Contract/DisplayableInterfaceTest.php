<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Contract;

use PhrameCms\Core\Contract\DisplayableInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

final class DisplayableInterfaceTest extends TestCase
{
    public function testValueObjectSatisfiesContractAndReturnsDisplayLabel(): void
    {
        $valueObject = new readonly class ('Ada Lovelace') implements DisplayableInterface {
            public function __construct(
                private string $label,
            ) {}

            public function displayLabel(): string
            {
                return $this->label;
            }
        };

        self::assertInstanceOf(DisplayableInterface::class, $valueObject);
        self::assertSame('Ada Lovelace', $this->extractDisplayLabel($valueObject));
    }

    public function testContractMethodSignatureMatchesSpecification(): void
    {
        $reflection = new ReflectionClass(DisplayableInterface::class);

        self::assertTrue($reflection->isInterface());
        self::assertTrue($reflection->hasMethod('displayLabel'));

        $method = $reflection->getMethod('displayLabel');
        $returnType = $method->getReturnType();

        self::assertTrue($method->isPublic());
        self::assertCount(0, $method->getParameters());
        self::assertInstanceOf(ReflectionNamedType::class, $returnType);
        self::assertSame('string', $returnType->getName());
        self::assertFalse($returnType->allowsNull());
    }

    private function extractDisplayLabel(DisplayableInterface $subject): string
    {
        return $subject->displayLabel();
    }
}
