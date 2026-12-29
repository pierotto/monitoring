<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class SameNameCheck implements CheckInterface
{
    public function name(): string
    {
        return 'passing';
    }

    public function check(): CheckResult
    {
        return CheckResult::ok();
    }
}
