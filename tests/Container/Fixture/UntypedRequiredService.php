<?php

declare(strict_types=1);

namespace PhrameCms\Core\Tests\Container\Fixture;

final class UntypedRequiredService
{
    public mixed $value;

    /**
     * @param mixed $untyped
     */
    public function __construct($untyped)
    {
        $this->value = $untyped;
    }
}
