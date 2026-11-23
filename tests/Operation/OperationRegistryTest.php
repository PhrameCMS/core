<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Operation;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Exception\OperationNotFoundException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PHPUnit\Framework\TestCase;

final class OperationRegistryTest extends TestCase
{
    public function testRegistersRetrievesAndListsOperations(): void
    {
        $opA = $this->createOperation('entity.get');
        $opB = $this->createOperation('entity.create');

        $registry = new OperationRegistry([$opA]);
        $registry->register($opB);

        self::assertTrue($registry->has('entity.get'));
        self::assertTrue($registry->has('entity.create'));
        self::assertFalse($registry->has('entity.delete'));

        self::assertSame($opA, $registry->get('entity.get'));
        self::assertSame($opB, $registry->get('entity.create'));
        self::assertSame([
            'entity.get' => $opA,
            'entity.create' => $opB,
        ], $registry->all());
    }

    public function testRejectsDuplicateOperationNames(): void
    {
        $registry = new OperationRegistry();
        $registry->register($this->createOperation('entity.create'));

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Duplicate operation name "entity.create".');

        $registry->register($this->createOperation('entity.create'));
    }

    public function testRejectsEmptyOperationName(): void
    {
        $registry = new OperationRegistry();

        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Operation name must be a non-empty string.');

        $registry->register($this->createOperation('   '));
    }

    public function testThrowsOperationNotFoundExceptionForUnknownOperation(): void
    {
        $registry = new OperationRegistry();

        try {
            $registry->get('missing.op');
            self::fail('Expected OperationNotFoundException.');
        } catch (OperationNotFoundException $e) {
            self::assertSame('missing.op', $e->operation());
            self::assertStringContainsString('missing.op', $e->getMessage());
        }
    }

    private function createOperation(string $name): OperationInterface
    {
        return new readonly class ($name) implements OperationInterface {
            public function __construct(private string $name) {}

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: $this->name,
                    description: 'Test operation ' . $this->name,
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                return new OperationResult();
            }
        };
    }
}
