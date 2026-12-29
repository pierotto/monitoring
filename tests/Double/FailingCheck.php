<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class FailingCheck implements CheckInterface
{
    public function name(): string
    {
        return 'failing';
    }

    public function check(): CheckResult
    {
        return CheckResult::failed('The average is 12 s, the limit is 10 s.');
    }
}
