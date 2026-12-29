<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class PreviousFailureIsSentCheck implements CheckInterface
{
    public function __construct(
        private RecordingTransport $recordingTransport,
    ) {
    }

    public function name(): string
    {
        return 'previous_failure_is_sent';
    }

    public function check(): CheckResult
    {
        return [] === $this->recordingTransport->events ? CheckResult::failed('Nothing is sent yet.') : CheckResult::ok();
    }
}
