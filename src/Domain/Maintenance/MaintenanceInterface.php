<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Domain\Maintenance;

interface MaintenanceInterface
{
    /**
     * The answer may change between two calls, a deploy does not wait for the checks.
     *
     * @phpstan-impure
     */
    public function isInProgress(): bool;
}
