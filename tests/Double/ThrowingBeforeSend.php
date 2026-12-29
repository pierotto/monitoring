<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Sentry\Event;

final readonly class ThrowingBeforeSend
{
    public function __invoke(Event $event): Event
    {
        throw new \LogicException('A mistake in the application');
    }
}
