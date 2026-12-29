<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Domain\Report;

/**
 * Never throws, a failure that cannot be reported must not stop the other checks.
 */
interface FailureReporterInterface
{
    /**
     * @return bool false when the report surely did not leave
     */
    public function report(string $checkName, string $reason): bool;

    /**
     * Waits until everything reported so far is sent.
     */
    public function flush(): void;
}
