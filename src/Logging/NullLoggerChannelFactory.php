<?php

declare(strict_types=1);

namespace PhrameCms\Core\Logging;

use InvalidArgumentException;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final readonly class NullLoggerChannelFactory implements LoggerChannelFactoryInterface
{
    private NullLogger $logger;

    public function __construct()
    {
        $this->logger = new NullLogger();
    }

    public function channel(string $channel): LoggerInterface
    {
        if (preg_match(self::CHANNEL_NAME_PATTERN, $channel) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid log channel name "%s"; expected pattern %s.',
                $channel,
                self::CHANNEL_NAME_PATTERN,
            ));
        }

        return $this->logger;
    }
}
