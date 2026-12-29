<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\History;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Remembers between runs a problem that is a failure only when it lasts.
 */
final readonly class ProblemHistory
{
    /**
     * After such a pause nobody knows whether the problem lasted.
     */
    private const int MAX_SECONDS_BETWEEN_RUNS = 86400;

    public function __construct(
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return OngoingProblem|null null when the cache does not work, so nobody can wait for the next run
     */
    public function record(string $checkName): ?OngoingProblem
    {
        $now = $this->clock->now();

        try {
            $item = $this->cache->getItem($this->key($checkName));
            $previous = $item->isHit() ? $item->get() : null;
            $problem = $previous instanceof OngoingProblem
                ? new OngoingProblem($previous->runs + 1, $previous->since)
                : new OngoingProblem(1, $now);
            $item->set($problem);
            $item->expiresAfter(self::MAX_SECONDS_BETWEEN_RUNS);

            return $this->cache->save($item) ? $problem : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function forget(string $checkName): void
    {
        try {
            $this->cache->deleteItem($this->key($checkName));
        } catch (\Throwable) {
            // At worst the next problem is reported sooner.
        }
    }

    private function key(string $checkName): string
    {
        return 'monitoring.' . \hash('xxh128', $checkName);
    }
}
