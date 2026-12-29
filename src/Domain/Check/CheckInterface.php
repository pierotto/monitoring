<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Domain\Check;

/**
 * An exception from any method is a failure of the check, the other checks still run.
 */
interface CheckInterface
{
    /**
     * Unique in the application and never changed: Sentry groups the failures by it.
     */
    public function name(): string;

    public function check(): CheckResult;
}
