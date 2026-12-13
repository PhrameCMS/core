<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;

interface LoggerChannelFactoryInterface
{
    public const string DEFAULT_CHANNEL = 'app';
    public const string CHANNEL_NAME_PATTERN = '/\A[a-z][a-z0-9_.-]{0,63}\z/';

    /**
     * Returns a PSR-3 logger bound to the given subsystem channel name.
     *
     * Implementations MUST cache and reuse channel instances by name so
     * repeated lookups incur zero allocation overhead.
     *
     * @throws InvalidArgumentException If $channel does not match CHANNEL_NAME_PATTERN
     */
    public function channel(string $channel): LoggerInterface;
}
