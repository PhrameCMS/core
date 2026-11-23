<?php

declare(strict_types=1);

namespace Phrame\Core\Contract;

use Phrame\Core\Schema\ValidationResult;

interface SchemaValidatorInterface
{
    /**
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $jsonSchema
     */
    public function validate(array $data, array $jsonSchema): ValidationResult;
}
