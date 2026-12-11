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

    public function testPatternDollarAnchorRejectsTrailingNewlineWhilePreservingUnicodeAndExplicitMultiline(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'origin' => ['type' => 'string', 'pattern' => '^https?://[A-Za-z0-9.-]+$'],
                'unicode' => ['type' => 'string', 'pattern' => '^[a-zæøå]+$'],
                'explicitNewline' => ['type' => 'string', 'pattern' => '^hello\n$'],
                'multiline' => ['type' => 'string', 'pattern' => '(?m)^line1$'],
            ],
        ];

        self::assertTrue($this->validator->validate([
            'origin' => 'https://example.com',
            'unicode' => 'æøå',
            'explicitNewline' => "hello\n",
            'multiline' => "line1\nline2",
        ], $schema)->isValid());

        $trailingLf = $this->validator->validate([
            'origin' => "https://example.com\n",
            'unicode' => "æøå\n",
        ], $schema);

        self::assertFalse($trailingLf->isValid());
        self::assertSame([
            ['/origin', 'pattern'],
            ['/unicode', 'pattern'],
        ], array_map(static fn($e): array => [$e->path, $e->keyword], $trailingLf->errors));

        $trailingCrLf = $this->validator->validate([
            'origin' => "https://example.com\r\n",
        ], $schema);

        self::assertFalse($trailingCrLf->isValid());
        self::assertSame([['/origin', 'pattern']], array_map(static fn($e): array => [$e->path, $e->keyword], $trailingCrLf->errors));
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

    public function testPcreBacktrackLimitErrorThrowsDistinctCoreException(): void
    {
        $previousBacktrackLimit = ini_set('pcre.backtrack_limit', '10');

        try {
            self::assertNotFalse($previousBacktrackLimit);

            $this->validator->validate(
                ['nested' => ['field' => str_repeat('a', 50) . 'c']],
                [
                    'type' => 'object',
                    'properties' => [
                        'nested' => [
                            'type' => 'object',
                            'properties' => [
                                'field' => ['type' => 'string', 'pattern' => '(?:a+)+$'],
                            ],
                        ],
                    ],
                ],
            );
            self::fail('Expected CoreException when PCRE backtrack limit is exhausted.');
        } catch (CoreException $e) {
            self::assertStringContainsString('PCRE runtime limit', $e->getMessage());
            self::assertStringContainsString('Backtrack limit exhausted', $e->getMessage());
            self::assertStringContainsString('/nested/field', $e->getMessage());
            self::assertStringContainsString('(?:a+)+$', $e->getMessage());
            self::assertStringNotContainsString('Invalid JSON Schema regex pattern', $e->getMessage());
        } finally {
            if ($previousBacktrackLimit !== false) {
                ini_set('pcre.backtrack_limit', $previousBacktrackLimit);
            }
        }
    }

    public function testPcreRecursionLimitErrorThrowsDistinctCoreException(): void
    {
        $previousJit = ini_set('pcre.jit', '0');
        $previousRecursionLimit = ini_set('pcre.recursion_limit', '5');

        try {
            self::assertNotFalse($previousJit);
            self::assertNotFalse($previousRecursionLimit);

            $this->validator->validate(
                ['nested' => ['field' => str_repeat('a', 20) . str_repeat('b', 20)]],
                [
                    'type' => 'object',
                    'properties' => [
                        'nested' => [
                            'type' => 'object',
                            'properties' => [
                                'field' => ['type' => 'string', 'pattern' => '^(a(?1)?b)$'],
                            ],
                        ],
                    ],
                ],
            );
            self::fail('Expected CoreException when PCRE recursion limit is exhausted.');
        } catch (CoreException $e) {
            self::assertStringContainsString('PCRE runtime limit', $e->getMessage());
            self::assertStringContainsString('Recursion limit exhausted', $e->getMessage());
            self::assertStringContainsString('/nested/field', $e->getMessage());
            self::assertStringContainsString('^(a(?1)?b)$', $e->getMessage());
            self::assertStringNotContainsString('Invalid JSON Schema regex pattern', $e->getMessage());
        } finally {
            if ($previousRecursionLimit !== false) {
                ini_set('pcre.recursion_limit', $previousRecursionLimit);
            }

            if ($previousJit !== false) {
                ini_set('pcre.jit', $previousJit);
            }
        }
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

    public function testValidatesConstWithStrictJsonValueSemantics(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'flagTrue' => ['const' => true],
                'flagFalse' => ['const' => false],
                'nil' => ['const' => null],
                'num' => ['const' => 1],
                'largeInt' => ['const' => 9007199254740992],
                'list' => ['const' => [1, 2]],
                'map' => ['const' => ['a' => 1, 'b' => 2]],
            ],
        ];

        $stdMap = new stdClass();
        $stdMap->b = 2;
        $stdMap->a = 1;

        self::assertTrue($this->validator->validate([
            'flagTrue' => true,
            'flagFalse' => false,
            'nil' => null,
            'num' => 1,
            'largeInt' => 9007199254740992,
            'list' => [1, 2],
            'map' => ['b' => 2, 'a' => 1],
        ], $schema)->isValid());

        self::assertTrue($this->validator->validate([
            'num' => 1.0,
            'list' => [1.0, 2.0],
            'map' => $stdMap,
        ], $schema)->isValid());

        $mismatch = $this->validator->validate([
            'flagTrue' => 1,
            'flagFalse' => 0,
            'nil' => false,
            'num' => true,
            'largeInt' => 9007199254740993,
            'list' => [2, 1],
            'map' => ['a' => 1, 'b' => 3],
        ], $schema);

        self::assertFalse($mismatch->isValid());
        self::assertSame([
            '/flagTrue',
            '/flagFalse',
            '/nil',
            '/num',
            '/largeInt',
            '/list',
            '/map',
        ], array_map(static fn($e): string => $e->path, $mismatch->errors));

        foreach ($mismatch->errors as $error) {
            self::assertSame('const', $error->keyword);
            self::assertSame('Value must equal the required constant.', $error->message);
        }

        // Root-level const check produces empty JSON Pointer path.
        $rootResult = $this->validator->validate(['a' => 2], ['const' => ['a' => 1]]);
        self::assertFalse($rootResult->isValid());
        self::assertCount(1, $rootResult->errors);
        self::assertSame('', $rootResult->errors[0]->path);
        self::assertSame('const', $rootResult->errors[0]->keyword);
    }

    public function testValidatesAllOfAcrossObjectsPrimitivesNestedAndBooleanSubschemas(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'code' => [
                    'type' => 'string',
                    'allOf' => [
                        ['minLength' => 3],
                        ['pattern' => '^[a-z]+$'],
                    ],
                ],
                'age' => [
                    'type' => 'integer',
                    'allOf' => [
                        ['minimum' => 18],
                        ['maximum' => 65],
                    ],
                ],
                'a/b~c' => [
                    'type' => 'string',
                ],
            ],
            'allOf' => [
                ['required' => ['code']],
                [
                    'allOf' => [
                        [
                            'properties' => [
                                'a/b~c' => ['minLength' => 2],
                            ],
                        ],
                    ],
                ],
                true,
            ],
        ];

        self::assertTrue($this->validator->validate([
            'code' => 'abc',
            'age' => 30,
            'a/b~c' => 'ok',
        ], $schema)->isValid());

        $failed = $this->validator->validate([
            'code' => 'A1',
            'age' => 12,
            'a/b~c' => 'x',
        ], $schema);

        self::assertFalse($failed->isValid());
        self::assertSame([
            ['/code', 'minLength'],
            ['/code', 'pattern'],
            ['/age', 'minimum'],
            ['/a~1b~0c', 'minLength'],
        ], array_map(static fn($e): array => [$e->path, $e->keyword], $failed->errors));

        $missingRequired = $this->validator->validate(['age' => 70], $schema);
        self::assertFalse($missingRequired->isValid());
        self::assertSame([
            ['/age', 'maximum'],
            ['/code', 'required'],
        ], array_map(static fn($e): array => [$e->path, $e->keyword], $missingRequired->errors));

        // Boolean false subschema inside allOf fails with keyword 'allOf'.
        $falseSubschema = $this->validator->validate(
            ['blocked' => 'value'],
            [
                'type' => 'object',
                'properties' => [
                    'blocked' => ['allOf' => [true, false]],
                ],
            ],
        );
        self::assertFalse($falseSubschema->isValid());
        self::assertCount(1, $falseSubschema->errors);
        self::assertSame('/blocked', $falseSubschema->errors[0]->path);
        self::assertSame('allOf', $falseSubschema->errors[0]->keyword);
        self::assertSame('Value is disallowed by subschema.', $falseSubschema->errors[0]->message);

        // Non-array allOf is safely ignored.
        self::assertTrue($this->validator->validate(['x' => 1], ['allOf' => 'not-an-array'])->isValid());
    }

    public function testValidatesIfThenElseSemanticsAndDoesNotEmitIfErrors(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'mode' => ['type' => 'string'],
                'endpoint' => ['type' => 'string'],
                'port' => ['type' => 'integer'],
                'value' => [
                    'if' => ['type' => 'string'],
                    'then' => ['minLength' => 3],
                    'else' => ['type' => 'integer', 'minimum' => 1],
                ],
            ],
            'if' => [
                'properties' => [
                    'mode' => ['const' => 'remote'],
                ],
                'required' => ['mode'],
            ],
            'then' => [
                'required' => ['endpoint'],
                'properties' => [
                    'endpoint' => ['pattern' => '^https://'],
                ],
            ],
            'else' => [
                'required' => ['port'],
                'properties' => [
                    'port' => ['minimum' => 1024],
                ],
            ],
        ];

        // if matches -> then passes, else (requiring port) is NOT evaluated.
        self::assertTrue($this->validator->validate([
            'mode' => 'remote',
            'endpoint' => 'https://example.com',
            'value' => 'abc',
        ], $schema)->isValid());

        // if matches -> then fails, else is NOT evaluated.
        $thenFailed = $this->validator->validate([
            'mode' => 'remote',
            'endpoint' => 'http://insecure.example.com',
            'value' => 'ab',
        ], $schema);
        self::assertFalse($thenFailed->isValid());
        self::assertSame([
            ['/value', 'minLength'],
            ['/endpoint', 'pattern'],
        ], array_map(static fn($e): array => [$e->path, $e->keyword], $thenFailed->errors));

        // if fails -> if errors are NOT emitted; else passes, then (requiring endpoint) is NOT evaluated.
        self::assertTrue($this->validator->validate([
            'mode' => 'local',
            'port' => 8080,
            'value' => 5,
        ], $schema)->isValid());

        // if fails -> if errors are NOT emitted; only else errors are emitted.
        $elseFailed = $this->validator->validate([
            'mode' => 'local',
            'port' => 80,
            'value' => 0,
        ], $schema);
        self::assertFalse($elseFailed->isValid());
        self::assertSame([
            ['/value', 'minimum'],
            ['/port', 'minimum'],
        ], array_map(static fn($e): array => [$e->path, $e->keyword], $elseFailed->errors));
    }

    public function testIfThenElseBoundaryAndBooleanSubschemaRules(): void
    {
        // if without then/else is a no-op even when if fails.
        self::assertTrue($this->validator->validate(
            ['a' => 'wrong'],
            ['if' => ['properties' => ['a' => ['const' => 'expected']]]],
        )->isValid());

        // if with then only: failing if produces zero errors.
        self::assertTrue($this->validator->validate(
            ['a' => 'other'],
            [
                'if' => ['properties' => ['a' => ['const' => 'trigger']]],
                'then' => ['required' => ['b']],
            ],
        )->isValid());

        // if with else only: matching if produces zero errors; failing if evaluates else.
        $elseOnlySchema = [
            'if' => ['properties' => ['a' => ['const' => 'ok']], 'required' => ['a']],
            'else' => ['required' => ['fallback']],
        ];
        self::assertTrue($this->validator->validate(['a' => 'ok'], $elseOnlySchema)->isValid());
        $elseOnlyFailure = $this->validator->validate(['a' => 'nope'], $elseOnlySchema);
        self::assertFalse($elseOnlyFailure->isValid());
        self::assertSame([['/fallback', 'required']], array_map(static fn($e): array => [$e->path, $e->keyword], $elseOnlyFailure->errors));

        // then and else without if are completely ignored per Draft 2020-12.
        self::assertTrue($this->validator->validate(
            ['a' => 1],
            [
                'then' => false,
                'else' => false,
            ],
        )->isValid());

        // Boolean if / then / else subschemas.
        $boolThenFail = $this->validator->validate(
            ['nested' => ['a/b' => 1]],
            [
                'properties' => [
                    'nested' => [
                        'if' => true,
                        'then' => false,
                        'else' => true,
                    ],
                ],
            ],
        );
        self::assertFalse($boolThenFail->isValid());
        self::assertCount(1, $boolThenFail->errors);
        self::assertSame('/nested', $boolThenFail->errors[0]->path);
        self::assertSame('then', $boolThenFail->errors[0]->keyword);
        self::assertSame('Value is disallowed by subschema.', $boolThenFail->errors[0]->message);

        $boolElseFail = $this->validator->validate(
            ['nested' => ['a/b' => 1]],
            [
                'properties' => [
                    'nested' => [
                        'if' => false,
                        'then' => true,
                        'else' => false,
                    ],
                ],
            ],
        );
        self::assertFalse($boolElseFail->isValid());
        self::assertCount(1, $boolElseFail->errors);
        self::assertSame('/nested', $boolElseFail->errors[0]->path);
        self::assertSame('else', $boolElseFail->errors[0]->keyword);
        self::assertSame('Value is disallowed by subschema.', $boolElseFail->errors[0]->message);

        self::assertTrue($this->validator->validate(['x' => 1], ['if' => true, 'then' => true, 'else' => false])->isValid());
        self::assertTrue($this->validator->validate(['x' => 1], ['if' => false, 'then' => false, 'else' => true])->isValid());

        // Malformed non-array/non-bool if is ignored and does not trigger then/else.
        self::assertTrue($this->validator->validate(
            ['x' => 1],
            ['if' => 'invalid-schema', 'then' => false, 'else' => false],
        )->isValid());
    }

    public function testInvalidRegexInsideNestedIfPreservesJsonPointerPath(): void
    {
        $this->expectException(CoreException::class);
        $this->expectExceptionMessage('Invalid JSON Schema regex pattern "[unclosed" at "/nested/field".');

        $this->validator->validate(
            ['nested' => ['field' => 'abc']],
            [
                'type' => 'object',
                'properties' => [
                    'nested' => [
                        'type' => 'object',
                        'if' => [
                            'properties' => [
                                'field' => ['type' => 'string', 'pattern' => '[unclosed'],
                            ],
                        ],
                        'then' => true,
                    ],
                ],
            ],
        );
    }

    public function testValidatesApiCorsWildcardOriginWithCredentialsCrossFieldInvariant(): void
    {
        $corsSchema = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => 'API CORS Configuration',
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'allowed_origins' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'pattern' => '^(\*|https?://[^/\s]+)$',
                    ],
                ],
                'allow_credentials' => [
                    'type' => 'boolean',
                ],
            ],
            'allOf' => [
                [
                    'if' => [
                        'properties' => [
                            'allow_credentials' => ['const' => true],
                        ],
                        'required' => ['allow_credentials'],
                    ],
                    'then' => [
                        'properties' => [
                            'allowed_origins' => [
                                'items' => [
                                    'type' => 'string',
                                    'pattern' => '^https?://[^/\s]+$',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        // Wildcard origin with allow_credentials: true MUST fail at /allowed_origins/0.
        $wildcardWithCreds = $this->validator->validate([
            'allow_credentials' => true,
            'allowed_origins' => ['*'],
        ], $corsSchema);
        self::assertFalse($wildcardWithCreds->isValid());
        self::assertCount(1, $wildcardWithCreds->errors);
        self::assertSame('/allowed_origins/0', $wildcardWithCreds->errors[0]->path);
        self::assertSame('pattern', $wildcardWithCreds->errors[0]->keyword);

        // Mixed explicit + wildcard origins with allow_credentials: true MUST fail at /allowed_origins/1.
        $mixedWithCreds = $this->validator->validate([
            'allow_credentials' => true,
            'allowed_origins' => ['https://app.example.com', '*'],
        ], $corsSchema);
        self::assertFalse($mixedWithCreds->isValid());
        self::assertCount(1, $mixedWithCreds->errors);
        self::assertSame('/allowed_origins/1', $mixedWithCreds->errors[0]->path);
        self::assertSame('pattern', $mixedWithCreds->errors[0]->keyword);

        // Explicit origins with allow_credentials: true MUST pass.
        self::assertTrue($this->validator->validate([
            'allow_credentials' => true,
            'allowed_origins' => ['https://app.example.com', 'http://localhost:3000'],
        ], $corsSchema)->isValid());

        // Wildcard origin with allow_credentials: false MUST pass with zero errors.
        self::assertTrue($this->validator->validate([
            'allow_credentials' => false,
            'allowed_origins' => ['*'],
        ], $corsSchema)->isValid());

        // Wildcard origin with allow_credentials omitted MUST pass with zero errors.
        self::assertTrue($this->validator->validate([
            'allowed_origins' => ['*'],
        ], $corsSchema)->isValid());

        // Empty allowed_origins with allow_credentials: true MUST pass.
        self::assertTrue($this->validator->validate([
            'allow_credentials' => true,
            'allowed_origins' => [],
        ], $corsSchema)->isValid());
    }
}
