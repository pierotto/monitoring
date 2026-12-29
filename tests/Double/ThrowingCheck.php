<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class ThrowingCheck implements CheckInterface
{
    public function name(): string
    {
        return 'throwing';
    }

    public function check(): CheckResult
    {
        throw new \RuntimeException('Cannot connect to "amqp://user:amqp-secret@queue.example.com/%2f"');
    }
}
