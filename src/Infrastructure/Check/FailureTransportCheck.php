<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Check;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class FailureTransportCheck implements CheckInterface
{
    public function __construct(
        private string $name,
        private MessageCounter $messageCounter,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function check(): CheckResult
    {
        $count = $this->messageCounter->count();

        return 0 === $count
            ? CheckResult::ok()
            : CheckResult::failed(\sprintf('Failed messages in the transport "%s": %d', $this->messageCounter->transportName, $count));
    }
}
