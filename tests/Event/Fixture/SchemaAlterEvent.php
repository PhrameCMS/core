<?php

declare(strict_types=1);

namespace Phrame\Core\Tests\Event\Fixture;

use Phrame\Core\Event\AlterEvent;

final class SchemaAlterEvent extends AlterEvent
{
    /**
     * @param array<string, array<string, mixed>> $fields
     * @param list<string> $trace
     */
    public function __construct(
        public readonly string $entityType,
        public array $fields = [],
        public array $trace = [],
    ) {}
}
