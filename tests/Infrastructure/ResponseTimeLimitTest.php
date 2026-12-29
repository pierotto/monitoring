<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Infrastructure;

use PHPUnit\Framework\Attributes\TestWith;
use Pierotto\Monitoring\Infrastructure\Check\ResponseTimeLimit;
use Pierotto\Monitoring\Infrastructure\History\ProblemHistory;
use Pierotto\Monitoring\Tests\Double\UnavailableCache;
use Pierotto\Monitoring\Tests\HistoryTestCase;

final class ResponseTimeLimitTest extends HistoryTestCase
{
    public function testLostCacheOnlyStartsTheCountingAgain(): void
    {
        $responseTimeLimit = new ResponseTimeLimit($this->problemHistory);
        $responseTimeLimit->check('page', 'The page', 2.0, 1.0);
        $responseTimeLimit->check('page', 'The page', 2.0, 1.0);
        $this->cache->clear();

        self::assertNull($responseTimeLimit->check('page', 'The page', 2.0, 1.0)->failureReason);
        self::assertNull($responseTimeLimit->check('page', 'The page', 2.0, 1.0)->failureReason);
        self::assertNotNull($responseTimeLimit->check('page', 'The page', 2.0, 1.0)->failureReason);
    }

    public function testChecksAreCountedSeparately(): void
    {
        $responseTimeLimit = new ResponseTimeLimit($this->problemHistory);
        $responseTimeLimit->check('first', 'The page', 2.0, 1.0);
        $responseTimeLimit->check('first', 'The page', 2.0, 1.0);

        self::assertNull($responseTimeLimit->check('second', 'The page', 2.0, 1.0)->failureReason);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testUnavailableCacheDoesNotHideASlowResponse(bool $isThrowing): void
    {
        $responseTimeLimit = new ResponseTimeLimit(new ProblemHistory(new UnavailableCache($isThrowing), $this->systemClock));

        self::assertNull($responseTimeLimit->check('page', 'The page', 0.5, 1.0)->failureReason);
        self::assertStringContainsString('The cache does not work', (string) $responseTimeLimit->check('page', 'The page', 2.0, 1.0)->failureReason);
    }
}
