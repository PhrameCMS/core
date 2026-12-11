<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final readonly class VariadicBuiltinService
{
    /** @var list<string> */
    public array $tags;

    public function __construct(
        public SampleService $sample,
        string ...$tags,
    ) {
        $this->tags = array_values($tags);
    }
}
