<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\History;

final readonly class OngoingProblem
{
    /**
     * @param int $runs how many runs in a row have seen the problem, this one included
     */
    public function __construct(
        public int $runs,
        public \DateTimeImmutable $since,
    ) {
    }
}
