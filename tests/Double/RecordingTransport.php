<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final class RecordingTransport implements TransportInterface
{
    /** @var list<Event> */
    public array $events = [];

    public int $flushedEvents = 0;

    public function send(Event $event): Result
    {
        $this->events[] = $event;

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        $this->flushedEvents = \count($this->events);

        return new Result(ResultStatus::success());
    }
}
