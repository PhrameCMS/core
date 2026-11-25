<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

interface DisplayableInterface
{
    /**
     * Returns a non-empty, human-readable display label representing this object.
     */
    public function displayLabel(): string;
}
