<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Check;

use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;
use Pierotto\Monitoring\Infrastructure\History\ProblemHistory;
use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;

final readonly class QueueLengthCheck implements CheckInterface
{
    public function __construct(
        private string $name,
        private int $maxMessages,
        private int $forMinutes,
        private MessageCounter $messageCounter,
        private ProblemHistory $problemHistory,
        private ClockInterface $clock,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function check(): CheckResult
    {
        $count = $this->messageCounter->count();
        if ($count <= $this->maxMessages) {
            $this->problemHistory->forget($this->name);

            return CheckResult::ok();
        }

        $reason = \sprintf('Messages in the transport "%s": %d, the limit is %d', $this->messageCounter->transportName, $count, $this->maxMessages);
        $ongoingProblem = $this->problemHistory->record($this->name);
        if (null === $ongoingProblem) {
            return CheckResult::failed($reason . '. The cache does not work, so it is not known for how long.');
        }

        $minutes = $this->clock->diffInMinutes($ongoingProblem->since, $this->clock->now());

        return $minutes >= $this->forMinutes
            ? CheckResult::failed(\sprintf('%s, exceeded for %d minutes.', $reason, (int) $minutes))
            : CheckResult::ok();
    }
}
