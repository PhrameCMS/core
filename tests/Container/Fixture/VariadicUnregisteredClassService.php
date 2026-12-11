<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final readonly class VariadicUnregisteredClassService
{
    /** @var list<RequiredArgService> */
    public array $items;

    public function __construct(
        RequiredArgService ...$items,
    ) {
        $this->items = array_values($items);
    }
}
