<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use PhrameCms\Core\Event\EventSubscription;

interface EventSubscriberInterface
{
    public const string SERVICE_TAG = 'phrame.event_subscriber';

    /**
     * @return list<EventSubscription>
     */
    public function subscriptions(): array;
}
