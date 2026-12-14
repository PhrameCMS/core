<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Schema;

use InvalidArgumentException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class ValidationResultTest extends TestCase
{
    public function testValidResultPayload(): void
    {
        $result = ValidationResult::valid();

        self::assertTrue($result->isValid());
        self::assertSame([], $result->errors);
        self::assertSame([], $result->errorsByPath());
        self::assertSame([
            'valid' => true,
            'errors' => [],
        ], $result->toArray());
    }

    public function testInvalidResultRejectsEmptyErrorList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least one ValidationError');

        ValidationResult::invalid([]);
    }

    public function testValidationErrorAndResultPayloadFormatting(): void
    {
        $errorWithKeyword = new ValidationError('/fields/title', 'Must be at least 3 characters.', 'minLength');
        $errorSecondSamePath = new ValidationError('/fields/title', 'Must match pattern.');
        $errorNestedItem = new ValidationError('/items/0/name', 'Required property is missing.', 'required');

        self::assertSame([
            'path' => '/fields/title',
            'message' => 'Must be at least 3 characters.',
            'keyword' => 'minLength',
        ], $errorWithKeyword->toArray());

        self::assertSame([
            'path' => '/fields/title',
            'message' => 'Must match pattern.',
        ], $errorSecondSamePath->toArray());

        $result = ValidationResult::invalid([
            $errorWithKeyword,
            $errorSecondSamePath,
            $errorNestedItem,
        ]);

        self::assertFalse($result->isValid());
        self::assertCount(3, $result->errors);
        self::assertSame([
            '/fields/title' => [
                'Must be at least 3 characters.',
                'Must match pattern.',
            ],
            '/items/0/name' => [
                'Required property is missing.',
            ],
        ], $result->errorsByPath());

        self::assertSame([
            'valid' => false,
            'errors' => [
                [
                    'path' => '/fields/title',
                    'message' => 'Must be at least 3 characters.',
                    'keyword' => 'minLength',
                ],
                [
                    'path' => '/fields/title',
                    'message' => 'Must match pattern.',
                ],
                [
                    'path' => '/items/0/name',
                    'message' => 'Required property is missing.',
                    'keyword' => 'required',
                ],
            ],
        ], $result->toArray());
    }

    public function testValidationExceptionFromResultFormatsMessageAndPayload(): void
    {
        $previous = new RuntimeException('inner');
        $result = ValidationResult::invalid([
            new ValidationError('/fields/title', 'Must be a string.', 'type'),
            new ValidationError('', 'Additional properties are not allowed.', 'additionalProperties'),
        ]);

        $exception = ValidationException::fromResult($result, code: 422, previous: $previous);

        self::assertSame(
            'Validation failed: /fields/title: Must be a string.; Additional properties are not allowed.',
            $exception->getMessage(),
        );
        self::assertSame(422, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
        self::assertSame($result, $exception->validationResult());
        self::assertSame($result->errors, $exception->errors());
        self::assertSame([
            'message' => 'Validation failed: /fields/title: Must be a string.; Additional properties are not allowed.',
            'errors' => [
                [
                    'path' => '/fields/title',
                    'message' => 'Must be a string.',
                    'keyword' => 'type',
                ],
                [
                    'path' => '',
                    'message' => 'Additional properties are not allowed.',
                    'keyword' => 'additionalProperties',
                ],
            ],
            'errors_by_path' => [
                '/fields/title' => ['Must be a string.'],
                '' => ['Additional properties are not allowed.'],
            ],
        ], $exception->toArray());
        self::assertArrayNotHasKey('errorsByPath', $exception->toArray());
    }

    public function testValidationExceptionCustomMessageAndValidFallback(): void
    {
        $result = ValidationResult::invalid([
            new ValidationError('/dryRun', 'Not supported.'),
        ]);

        $custom = ValidationException::fromResult($result, 'Custom validation error.');
        self::assertSame('Custom validation error.', $custom->getMessage());

        $emptyMessage = ValidationException::fromResult($result, '');
        self::assertSame('Validation failed: /dryRun: Not supported.', $emptyMessage->getMessage());

        $fromValid = ValidationException::fromResult(ValidationResult::valid());
        self::assertSame('Validation failed.', $fromValid->getMessage());
        self::assertSame([], $fromValid->errors());

        $direct = new ValidationException('Operation does not support dry-run.');
        self::assertSame('Operation does not support dry-run.', $direct->getMessage());
        self::assertTrue($direct->validationResult()->isValid());
        self::assertSame([
            'message' => 'Operation does not support dry-run.',
            'errors' => [],
            'errors_by_path' => [],
        ], $direct->toArray());
        self::assertArrayNotHasKey('errorsByPath', $direct->toArray());
    }

    public function testSchemaDtosAreFinalReadonly(): void
    {
        foreach ([ValidationError::class, ValidationResult::class] as $class) {
            $reflection = new ReflectionClass($class);
            self::assertTrue($reflection->isFinal());
            self::assertTrue($reflection->isReadOnly());
        }
    }
}
