<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use Psr\Container\ContainerInterface;

interface TaggedContainerInterface extends ContainerInterface
{
    /**
     * Returns services registered under the given tag, ordered by descending priority.
     *
     * @return iterable<int, mixed>
     */
    public function tagged(string $tag): iterable;
}
