<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Schema;

use PhrameCms\Core\Exception\CoreException;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;
use stdClass;

final class JsonSchemaValidatorTest extends TestCase
{
    private JsonSchemaValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new JsonSchemaValidator();
    }

    public function testValidatesAllSupportedPrimitiveAndCompositeTypes(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['str', 'int', 'numInt', 'numFloat', 'bool', 'arr', 'obj', 'nil', 'nullable'],
            'properties' => [
                'str' => ['type' => 'string'],
                'int' => ['type' => 'integer'],
                'numInt' => ['type' => 'number'],
                'numFloat' => ['type' => 'number'],
                'bool' => ['type' => 'boolean'],
                'arr' => ['type' => 'array'],
                'obj' => ['type' => 'object'],
                'nil' => ['type' => 'null'],
                'nullable' => ['type' => ['string', 'null']],
                'emptyObj' => ['type' => 'object'],
                'emptyArr' => ['type' => 'array'],
                'stdObj' => ['type' => 'object'],
            ],
            'additionalProperties' => false,
        ];

        $result = $this->validator->validate([
            'str' => 'hello',
            'int' => 42,
            'numInt' => 7,
            'numFloat' => 3.14,
            'bool' => true,
            'arr' => ['a', 'b'],
            'obj' => ['nested' => true],
            'nil' => null,
            'nullable' => null,
            'emptyObj' => [],
            'emptyArr' => [],
            'stdObj' => new stdClass(),
        ], $schema);

        self::assertTrue($result->isValid());
        self::assertSame([], $result->errors);
    }

    public function testRejectsTypeMismatchesStrictly(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'str' => ['type' => 'string'],
                'intFromFloat' => ['type' => 'integer'],
                'intFromBool' => ['type' => 'integer'],
                'numFromString' => ['type' => 'number'],
                'numFromNan' => ['type' => 'number'],
                'numFromInf' => ['type' => 'number'],
                'arrFromAssoc' => ['type' => 'array'],
                'objFromList' => ['type' => 'object'],
                'nullable' => ['type' => ['string', 'null']],
            ],
        ];

        $result = $this->validator->validate([
            'str' => 123,
            'intFromFloat' => 1.5,
            'intFromBool' => true,
            'numFromString' => '123',
            'numFromNan' => NAN,
            'numFromInf' => INF,
            'arrFromAssoc' => ['a' => 1],
            'objFromList' => ['a', 'b'],
            'nullable' => 99,
        ], $schema);

        self::assertFalse($result->isValid());
        self::assertSame([
            '/str',
            '/intFromFloat',
            '/intFromBool',
            '/numFromString',
            '/numFromNan',
            '/numFromInf',
            '/arrFromAssoc',
            '/objFromList',
            '/nullable',
        ], array_map(static fn($e): string => $e->path, $result->errors));

        foreach ($result->errors as $error) {
            self::assertSame('type', $error->keyword);
        }
    }

    public function testValidatesStringConstraintsIncludingUtf8AndSlashesInPattern(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 5],
                'slug' => ['type' => 'string', 'pattern' => '^[a-z0-9]+/[a-z0-9]+$'],
                'escaped' => ['type' => 'string', 'pattern' => '^a\/b$'],
            ],
        ];

        // 'æøå' is 3 Unicode code points (6 UTF-8 bytes), so it must satisfy minLength: 3 and maxLength: 5.
        self::assertTrue($this->validator->validate([
            'title' => 'æøå',
            'slug' => 'blog/post1',
            'escaped' => 'a/b',
        ], $schema)->isValid());

        $tooShort = $this->validator->validate([
            'title' => 'æø',
            'slug' => 'INVALID',
            'escaped' => 'a-b',
        ], $schema);

        self::assertFalse($tooShort->isValid());
        self::assertSame([
            '/title' => 'minLength',
            '/slug' => 'pattern',
            '/escaped' => 'pattern',
        ], array_combine(
            array_map(static fn($e): string => $e->path, $tooShort->errors),
            array_map(static fn($e): ?string => $e->keyword, $tooShort->errors),
        ));

        $tooLong = $this->validator->validate(['title' => 'æøåæøå'], $schema);
        self::assertFalse($tooLong->isValid());
        self::assertSame('/title', $tooLong->errors[0]->path);
        self::assertSame('maxLength', $tooLong->errors[0]->keyword);
    }

    public function testInvalidRegexPatternThrowsCoreException(): void
    {
        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Invalid JSON Schema regex pattern');

        $this->validator->validate(
            ['value' => 'abc'],
            [
                'type' => 'object',
                'properties' => [
                    'value' => ['type' => 'string', 'pattern' => '[unclosed'],
                ],
            ],
        );
    }

    public function testValidatesNumericMinimumAndMaximum(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                'score' => ['type' => 'number', 'minimum' => 0.0, 'maximum' => 1.5],
            ],
        ];

        self::assertTrue($this->validator->validate(['count' => 1, 'score' => 0.0], $schema)->isValid());
        self::assertTrue($this->validator->validate(['count' => 10, 'score' => 1.5], $schema)->isValid());

        $result = $this->validator->validate(['count' => 0, 'score' => 1.6], $schema);
        self::assertFalse($result->isValid());
        self::assertCount(2, $result->errors);
        self::assertSame('/count', $result->errors[0]->path);
        self::assertSame('minimum', $result->errors[0]->keyword);
        self::assertSame('/score', $result->errors[1]->path);
        self::assertSame('maximum', $result->errors[1]->keyword);
    }

    public function testValidatesEnumWithStrictJsonEquality(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'status' => ['enum' => ['draft', 'published']],
                'weight' => ['enum' => [1, 2.5]],
                'meta' => ['enum' => [['a' => 1, 'b' => 2]]],
            ],
        ];

        self::assertTrue($this->validator->validate([
            'status' => 'draft',
            'weight' => 1.0,
            'meta' => ['b' => 2, 'a' => 1],
        ], $schema)->isValid());

        $result = $this->validator->validate([
            'status' => 'archived',
            'weight' => true,
            'meta' => ['a' => 1, 'b' => 3],
        ], $schema);

        self::assertFalse($result->isValid());
        self::assertCount(3, $result->errors);
        self::assertSame(['/status', '/weight', '/meta'], array_map(static fn($e): string => $e->path, $result->errors));

        // 64-bit integers beyond 2^53 must not falsely match via float truncation.
        $largeIntSchema = [
            'type' => 'object',
            'properties' => [
                'id' => ['enum' => [9007199254740992]],
            ],
        ];
        self::assertTrue($this->validator->validate(['id' => 9007199254740992], $largeIntSchema)->isValid());
        self::assertFalse($this->validator->validate(['id' => 9007199254740993], $largeIntSchema)->isValid());
    }

    public function testMalformedUtf8InputProducesPatternValidationErrorInsteadOfCoreException(): void
    {
        $result = $this->validator->validate(
            ['value' => "\xFF\xFE"],
            [
                'type' => 'object',
                'properties' => [
                    'value' => ['type' => 'string', 'pattern' => '^[a-z]+$'],
                ],
            ],
        );

        self::assertFalse($result->isValid());
        self::assertCount(1, $result->errors);
        self::assertSame('/value', $result->errors[0]->path);
        self::assertSame('pattern', $result->errors[0]->keyword);
    }

    public function testValidatesNestedObjectsArraysAndProducesJsonPointerPaths(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['fields', 'items'],
            'additionalProperties' => false,
            'properties' => [
                'fields' => [
                    'type' => 'object',
                    'required' => ['title'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 3],
                    ],
                ],
                'items' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 2,
                    'items' => [
                        'type' => 'object',
                        'required' => ['name'],
                        'properties' => [
                            'name' => ['type' => 'string', 'minLength' => 2],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];

        $result = $this->validator->validate([
            'fields' => ['title' => 'Hi'],
            'items' => [
                ['extra' => true],
                ['name' => 'Ok'],
                ['name' => 'A'],
            ],
            'unexpected' => 'nope',
        ], $schema);

        self::assertFalse($result->isValid());

        $errorsByPath = $result->errorsByPath();
        self::assertArrayHasKey('/fields/title', $errorsByPath);
        self::assertArrayHasKey('/items', $errorsByPath);
        self::assertArrayHasKey('/items/0/name', $errorsByPath);
        self::assertArrayHasKey('/items/0/extra', $errorsByPath);
        self::assertArrayHasKey('/items/2/name', $errorsByPath);
        self::assertArrayHasKey('/unexpected', $errorsByPath);
    }

    public function testValidatesAdditionalPropertiesSubschemaAndJsonPointerEscaping(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'a/b~c' => ['type' => 'string'],
            ],
            'additionalProperties' => ['type' => 'integer'],
        ];

        $result = $this->validator->validate([
            'a/b~c' => 123,
            'dynamic' => 'not-an-int',
        ], $schema);

        self::assertFalse($result->isValid());
        self::assertCount(2, $result->errors);
        self::assertSame('/a~1b~0c', $result->errors[0]->path);
        self::assertSame('/dynamic', $result->errors[1]->path);
    }

    public function testValidatesEmptyArrayAsEmptyObjectWithRequiredPropertiesAndMinItems(): void
    {
        $objectSchema = [
            'type' => 'object',
            'required' => ['title'],
            'properties' => ['title' => ['type' => 'string']],
        ];

        $objectResult = $this->validator->validate([], $objectSchema);
        self::assertFalse($objectResult->isValid());
        self::assertCount(1, $objectResult->errors);
        self::assertSame('/title', $objectResult->errors[0]->path);
        self::assertSame('required', $objectResult->errors[0]->keyword);

        $arraySchema = [
            'type' => 'array',
            'minItems' => 1,
            'items' => ['type' => 'string'],
        ];

        $arrayResult = $this->validator->validate([], $arraySchema);
        self::assertFalse($arrayResult->isValid());
        self::assertCount(1, $arrayResult->errors);
        self::assertSame('', $arrayResult->errors[0]->path);
        self::assertSame('minItems', $arrayResult->errors[0]->keyword);
    }

    public function testNullPropertyValueSatisfiesRequiredAndIsValidatedAgainstType(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['title'],
            'properties' => [
                'title' => ['type' => 'string'],
            ],
        ];

        $result = $this->validator->validate(['title' => null], $schema);

        self::assertFalse($result->isValid());
        self::assertCount(1, $result->errors);
        self::assertSame('/title', $result->errors[0]->path);
        self::assertSame('type', $result->errors[0]->keyword);
    }
}
