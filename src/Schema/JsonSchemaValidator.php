<?php

declare(strict_types=1);

namespace PhrameCms\Core\Schema;

use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Exception\CoreException;
use stdClass;

/**
 * Lightweight JSON Schema draft 2020-12 subset validator for CMS operations and configs.
 *
 * Supported keywords: `type` (`string`, `integer`, `number`, `boolean`, `array`, `object`, `null`),
 * `required`, `properties`, `additionalProperties`, `enum`, `const`, `allOf`, `if`, `then`, `else`,
 * `minLength`, `maxLength`, `pattern`, `minimum`, `maximum`, `items`, `minItems`, `maxItems`,
 * with RFC 6901 JSON Pointer error paths.
 */
final readonly class JsonSchemaValidator implements SchemaValidatorInterface
{
    public function validate(array $data, array $jsonSchema): ValidationResult
    {
        /** @var list<ValidationError> $errors */
        $errors = [];

        $this->validateNode($data, $jsonSchema, '', $errors);

        if ($errors === []) {
            return ValidationResult::valid();
        }

        return ValidationResult::invalid($errors);
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateNode(mixed $value, array $schema, string $path, array &$errors): void
    {
        /** @var list<string>|null $allowedTypes */
        $allowedTypes = null;

        if (array_key_exists('type', $schema)) {
            $allowedTypes = $this->normalizeTypes($schema['type']);

            if ($allowedTypes !== []) {
                $matched = false;

                foreach ($allowedTypes as $type) {
                    if ($this->matchesType($value, $type)) {
                        $matched = true;
                        break;
                    }
                }

                if (!$matched) {
                    $expected = count($allowedTypes) === 1
                        ? $allowedTypes[0]
                        : implode(' or ', $allowedTypes);
                    $errors[] = new ValidationError(
                        path: $path,
                        message: sprintf('Expected value of type %s, got %s.', $expected, self::describeType($value)),
                        keyword: 'type',
                    );

                    return;
                }
            }
        }

        if (array_key_exists('const', $schema) && !self::jsonEquals($value, $schema['const'])) {
            $errors[] = new ValidationError(
                path: $path,
                message: 'Value must equal the required constant.',
                keyword: 'const',
            );
        }

        if (array_key_exists('enum', $schema) && is_array($schema['enum'])) {
            $enumMatched = false;

            foreach ($schema['enum'] as $candidate) {
                if (self::jsonEquals($value, $candidate)) {
                    $enumMatched = true;
                    break;
                }
            }

            if (!$enumMatched) {
                $errors[] = new ValidationError(
                    path: $path,
                    message: 'Value must be one of the allowed enum values.',
                    keyword: 'enum',
                );
            }
        }

        if (is_string($value)) {
            $this->validateString($value, $schema, $path, $errors);
        } elseif (is_int($value) || is_float($value)) {
            $this->validateNumber($value, $schema, $path, $errors);
        } else {
            if ($this->shouldValidateAsObject($value, $allowedTypes)) {
                $object = $value instanceof stdClass ? get_object_vars($value) : $value;
                assert(is_array($object));
                $this->validateObject($object, $schema, $path, $errors);
            }

            if ($this->shouldValidateAsArray($value, $allowedTypes)) {
                assert(is_array($value));
                $this->validateArray($value, $schema, $path, $errors);
            }
        }

        $this->validateApplicators($value, $schema, $path, $errors);
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateApplicators(mixed $value, array $schema, string $path, array &$errors): void
    {
        if (array_key_exists('allOf', $schema) && is_array($schema['allOf'])) {
            foreach ($schema['allOf'] as $subschema) {
                $this->validateSubschema($value, $subschema, $path, $errors, 'allOf');
            }
        }

        if (array_key_exists('if', $schema) && (is_array($schema['if']) || is_bool($schema['if']))) {
            if ($this->matchesSubschema($value, $schema['if'], $path)) {
                if (array_key_exists('then', $schema)) {
                    $this->validateSubschema($value, $schema['then'], $path, $errors, 'then');
                }
            } elseif (array_key_exists('else', $schema)) {
                $this->validateSubschema($value, $schema['else'], $path, $errors, 'else');
            }
        }
    }

    /**
     * @param list<ValidationError> $errors
     */
    private function validateSubschema(
        mixed $value,
        mixed $subschema,
        string $path,
        array &$errors,
        string $keyword,
    ): void {
        if ($subschema === false) {
            $errors[] = new ValidationError(
                path: $path,
                message: 'Value is disallowed by subschema.',
                keyword: $keyword,
            );
        } elseif (is_array($subschema)) {
            /** @var array<string, mixed> $typedSubschema */
            $typedSubschema = $subschema;
            $this->validateNode($value, $typedSubschema, $path, $errors);
        }
    }

    /**
     * @param array<array-key, mixed>|bool $subschema
     */
    private function matchesSubschema(mixed $value, array|bool $subschema, string $path): bool
    {
        if (is_bool($subschema)) {
            return $subschema;
        }

        /** @var list<ValidationError> $probeErrors */
        $probeErrors = [];
        /** @var array<string, mixed> $typedSubschema */
        $typedSubschema = $subschema;
        $this->validateNode($value, $typedSubschema, $path, $probeErrors);

        return $probeErrors === [];
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateString(string $value, array $schema, string $path, array &$errors): void
    {
        $length = mb_strlen($value, 'UTF-8');

        if (isset($schema['minLength']) && is_int($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Must be at least %d character(s) long.', $schema['minLength']),
                keyword: 'minLength',
            );
        }

        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Must be at most %d character(s) long.', $schema['maxLength']),
                keyword: 'maxLength',
            );
        }

        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $regex = self::compilePattern($schema['pattern']);
            $matched = @preg_match($regex, $value);

            if ($matched === false) {
                $pregError = preg_last_error();

                if ($pregError === PREG_BAD_UTF8_ERROR || $pregError === PREG_BAD_UTF8_OFFSET_ERROR) {
                    $errors[] = new ValidationError(
                        path: $path,
                        message: sprintf('Must be valid UTF-8 matching pattern "%s".', $schema['pattern']),
                        keyword: 'pattern',
                    );

                    return;
                }

                if (
                    $pregError === PREG_BACKTRACK_LIMIT_ERROR
                    || $pregError === PREG_RECURSION_LIMIT_ERROR
                    || $pregError === PREG_JIT_STACKLIMIT_ERROR
                ) {
                    throw new CoreException(
                        sprintf(
                            'JSON Schema regex pattern "%s" failed at "%s" due to PCRE runtime limit (%s).',
                            $schema['pattern'],
                            $path,
                            preg_last_error_msg(),
                        ),
                    );
                }

                throw new CoreException(
                    sprintf('Invalid JSON Schema regex pattern "%s" at "%s".', $schema['pattern'], $path),
                );
            }

            if ($matched !== 1) {
                $errors[] = new ValidationError(
                    path: $path,
                    message: sprintf('Must match pattern "%s".', $schema['pattern']),
                    keyword: 'pattern',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateNumber(int|float $value, array $schema, string $path, array &$errors): void
    {
        if (
            isset($schema['minimum'])
            && (is_int($schema['minimum']) || is_float($schema['minimum']))
            && $value < $schema['minimum']
        ) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Must be greater than or equal to %s.', (string) $schema['minimum']),
                keyword: 'minimum',
            );
        }

        if (
            isset($schema['maximum'])
            && (is_int($schema['maximum']) || is_float($schema['maximum']))
            && $value > $schema['maximum']
        ) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Must be less than or equal to %s.', (string) $schema['maximum']),
                keyword: 'maximum',
            );
        }
    }

    /**
     * @param array<array-key, mixed> $object
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateObject(array $object, array $schema, string $path, array &$errors): void
    {
        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $requiredProperty) {
                if (!is_string($requiredProperty)) {
                    continue;
                }

                if (!array_key_exists($requiredProperty, $object)) {
                    $errors[] = new ValidationError(
                        path: self::joinPath($path, $requiredProperty),
                        message: sprintf('Required property "%s" is missing.', $requiredProperty),
                        keyword: 'required',
                    );
                }
            }
        }

        /** @var array<array-key, mixed> $properties */
        $properties = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];

        foreach ($properties as $propertyName => $propertySchema) {
            if (!array_key_exists($propertyName, $object)) {
                continue;
            }

            $propertyPath = self::joinPath($path, (string) $propertyName);

            if ($propertySchema === false) {
                $errors[] = new ValidationError(
                    path: $propertyPath,
                    message: sprintf('Property "%s" is not allowed.', (string) $propertyName),
                    keyword: 'properties',
                );
                continue;
            }

            if (is_array($propertySchema)) {
                /** @var array<string, mixed> $typedPropertySchema */
                $typedPropertySchema = $propertySchema;
                $this->validateNode($object[$propertyName], $typedPropertySchema, $propertyPath, $errors);
            }
        }

        if (array_key_exists('additionalProperties', $schema)) {
            $additionalProperties = $schema['additionalProperties'];

            if ($additionalProperties === false) {
                foreach ($object as $key => $_value) {
                    if (!array_key_exists($key, $properties)) {
                        $errors[] = new ValidationError(
                            path: self::joinPath($path, (string) $key),
                            message: sprintf('Additional property "%s" is not allowed.', (string) $key),
                            keyword: 'additionalProperties',
                        );
                    }
                }
            } elseif (is_array($additionalProperties)) {
                /** @var array<string, mixed> $typedAdditionalSchema */
                $typedAdditionalSchema = $additionalProperties;

                foreach ($object as $key => $propertyValue) {
                    if (!array_key_exists($key, $properties)) {
                        $this->validateNode(
                            $propertyValue,
                            $typedAdditionalSchema,
                            self::joinPath($path, (string) $key),
                            $errors,
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<array-key, mixed> $items
     * @param array<string, mixed> $schema
     * @param list<ValidationError> $errors
     */
    private function validateArray(array $items, array $schema, string $path, array &$errors): void
    {
        $count = count($items);

        if (isset($schema['minItems']) && is_int($schema['minItems']) && $count < $schema['minItems']) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Array must contain at least %d item(s).', $schema['minItems']),
                keyword: 'minItems',
            );
        }

        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $count > $schema['maxItems']) {
            $errors[] = new ValidationError(
                path: $path,
                message: sprintf('Array must contain at most %d item(s).', $schema['maxItems']),
                keyword: 'maxItems',
            );
        }

        if (array_key_exists('items', $schema)) {
            $itemSchema = $schema['items'];

            if ($itemSchema === false) {
                foreach ($items as $index => $_item) {
                    $errors[] = new ValidationError(
                        path: self::joinPath($path, (string) $index),
                        message: 'Additional array items are not allowed.',
                        keyword: 'items',
                    );
                }
            } elseif (is_array($itemSchema)) {
                /** @var array<string, mixed> $typedItemSchema */
                $typedItemSchema = $itemSchema;

                foreach ($items as $index => $item) {
                    $this->validateNode($item, $typedItemSchema, self::joinPath($path, (string) $index), $errors);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeTypes(mixed $typeSpec): array
    {
        if (is_string($typeSpec)) {
            return [$typeSpec];
        }

        if (is_array($typeSpec)) {
            $types = [];

            foreach ($typeSpec as $type) {
                if (is_string($type)) {
                    $types[] = $type;
                }
            }

            return $types;
        }

        return [];
    }

    private function matchesType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => (is_int($value) || is_float($value)) && !is_nan((float) $value) && !is_infinite((float) $value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            'array' => is_array($value) && array_is_list($value),
            'object' => $value instanceof stdClass || (is_array($value) && ($value === [] || !array_is_list($value))),
            default => false,
        };
    }

    /**
     * @param list<string>|null $allowedTypes
     */
    private function shouldValidateAsObject(mixed $value, ?array $allowedTypes): bool
    {
        if (!$this->matchesType($value, 'object')) {
            return false;
        }

        if ($allowedTypes !== null && !in_array('object', $allowedTypes, true)) {
            return false;
        }

        return true;
    }

    /**
     * @param list<string>|null $allowedTypes
     */
    private function shouldValidateAsArray(mixed $value, ?array $allowedTypes): bool
    {
        if (!$this->matchesType($value, 'array')) {
            return false;
        }

        if ($allowedTypes !== null && !in_array('array', $allowedTypes, true)) {
            return false;
        }

        return true;
    }

    private static function describeType(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return 'boolean';
        }

        if (is_int($value)) {
            return 'integer';
        }

        if (is_float($value)) {
            return 'number';
        }

        if (is_string($value)) {
            return 'string';
        }

        if ($value instanceof stdClass) {
            return 'object';
        }

        if (is_array($value)) {
            return array_is_list($value) ? 'array' : 'object';
        }

        return get_debug_type($value);
    }

    private static function joinPath(string $basePath, string $segment): string
    {
        return $basePath . '/' . str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    private static function compilePattern(string $pattern): string
    {
        $escaped = '';
        $length = strlen($pattern);
        $escaping = false;

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($escaping) {
                $escaped .= $char;
                $escaping = false;
                continue;
            }

            if ($char === '\\') {
                $escaped .= $char;
                $escaping = true;
                continue;
            }

            if ($char === '/') {
                $escaped .= '\\/';
                continue;
            }

            $escaped .= $char;
        }

        return '/' . $escaped . '/uD';
    }

    private static function jsonEquals(mixed $left, mixed $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if (is_int($left) && is_int($right)) {
            return false;
        }

        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return !is_nan((float) $left)
                && !is_nan((float) $right)
                && (float) $left === (float) $right;
        }

        if ($left instanceof stdClass) {
            $left = get_object_vars($left);
        }

        if ($right instanceof stdClass) {
            $right = get_object_vars($right);
        }

        if (!is_array($left) || !is_array($right)) {
            return false;
        }

        if (count($left) !== count($right)) {
            return false;
        }

        $leftIsList = array_is_list($left);
        $rightIsList = array_is_list($right);

        if ($leftIsList !== $rightIsList) {
            return false;
        }

        if ($leftIsList) {
            foreach ($left as $index => $item) {
                if (!array_key_exists($index, $right) || !self::jsonEquals($item, $right[$index])) {
                    return false;
                }
            }

            return true;
        }

        foreach ($left as $key => $item) {
            if (!array_key_exists($key, $right) || !self::jsonEquals($item, $right[$key])) {
                return false;
            }
        }

        return true;
    }
}
