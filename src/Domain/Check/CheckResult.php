<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Domain\Check;

final readonly class CheckResult
{
    private function __construct(
        public ?string $failureReason,
    ) {
    }

    public static function ok(): self
    {
        return new self(null);
    }

    public static function failed(string $reason): self
    {
        return new self($reason);
    }
}
