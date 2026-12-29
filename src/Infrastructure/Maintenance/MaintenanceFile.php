<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Maintenance;

use Pierotto\Monitoring\Domain\Maintenance\MaintenanceInterface;
use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;

/**
 * A deploy creates the file and removes it at the end. The script for cron looks at it in the same way.
 */
final readonly class MaintenanceFile implements MaintenanceInterface
{
    /**
     * An older file was left behind by a deploy that failed. The same number is in resources/monitoring.sh.
     */
    private const int MAX_AGE_SECONDS = 900;

    public function __construct(
        private ?string $path,
        private ClockInterface $clock,
    ) {
    }

    public function isInProgress(): bool
    {
        if (null === $this->path) {
            return false;
        }

        \clearstatcache(true, $this->path);
        // A directory changes all the time.
        if (!\is_file($this->path)) {
            return false;
        }

        $changedAt = @\filemtime($this->path);
        if (false === $changedAt) {
            return false;
        }

        $age = $this->clock->now()->getTimestamp() - $changedAt;

        return $age >= 0 && $age < self::MAX_AGE_SECONDS;
    }
}
