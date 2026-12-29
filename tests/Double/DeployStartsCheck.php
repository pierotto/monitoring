<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

/**
 * A deploy starts while the check runs, and the page answers with its maintenance.
 */
final readonly class DeployStartsCheck implements CheckInterface
{
    public function name(): string
    {
        return 'deploy_starts';
    }

    public function check(): CheckResult
    {
        \touch((string) \getenv('MONITORING_MAINTENANCE_FILE'));

        return CheckResult::failed('Status 503 instead of 200');
    }
}
