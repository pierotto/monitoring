<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Application\Dto;

final readonly class CheckOutcome
{
    /**
     * @param string|null $failureReason without secrets, null when the check passed or was skipped
     */
    public function __construct(
        public string $checkName,
        public ?string $failureReason = null,
        public bool $isReported = false,
        public bool $isSkipped = false,
    ) {
    }
}
