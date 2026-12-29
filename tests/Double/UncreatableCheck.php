<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class UncreatableCheck implements CheckInterface
{
    public function __construct()
    {
        throw new \RuntimeException('No configuration');
    }

    public function name(): string
    {
        return 'uncreatable';
    }

    public function check(): CheckResult
    {
        return CheckResult::ok();
    }
}
