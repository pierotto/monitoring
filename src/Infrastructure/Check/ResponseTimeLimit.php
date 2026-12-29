<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Check;

use Pierotto\Monitoring\Domain\Check\CheckResult;
use Pierotto\Monitoring\Infrastructure\History\ProblemHistory;

/**
 * One slow response happens, more of them in a row are a failure.
 */
final readonly class ResponseTimeLimit
{
    private const int TOLERATED_RUNS = 2;

    public function __construct(
        private ProblemHistory $problemHistory,
    ) {
    }

    /**
     * @param string $subject the beginning of the reason: "The database"
     */
    public function check(string $checkName, string $subject, float $seconds, float $limit): CheckResult
    {
        if ($seconds <= $limit) {
            $this->forget($checkName);

            return CheckResult::ok();
        }

        $reason = \sprintf('%s answered in %.2F s, the limit is %s s', $subject, $seconds, $limit);
        $ongoingProblem = $this->problemHistory->record($checkName);
        if (null === $ongoingProblem) {
            return CheckResult::failed($reason . '. The cache does not work, so it is not known for how many runs.');
        }

        return $ongoingProblem->runs > self::TOLERATED_RUNS
            ? CheckResult::failed(\sprintf('%s, %d times in a row.', $reason, $ongoingProblem->runs))
            : CheckResult::ok();
    }

    /**
     * For a failure of another kind, slow responses around it are not in a row.
     */
    public function forget(string $checkName): void
    {
        $this->problemHistory->forget($checkName);
    }
}
