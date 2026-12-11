<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

use Psr\Clock\ClockInterface;

final readonly class VariadicRegisteredClassService
{
    /** @var list<SampleService> */
    public array $items;

    public function __construct(
        public ClockInterface $clock,
        SampleService ...$items,
    ) {
        $this->items = array_values($items);
    }
}
