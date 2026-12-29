<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Infrastructure;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Pierotto\Monitoring\Domain\Check\CheckResult;
use Pierotto\Monitoring\Infrastructure\Check\FailureTransportCheck;
use Pierotto\Monitoring\Infrastructure\Check\MessageCounter;
use Pierotto\Monitoring\Infrastructure\Check\QueueLengthCheck;
use Pierotto\Monitoring\Infrastructure\History\ProblemHistory;
use Pierotto\Monitoring\Tests\Double\CountingTransport;
use Pierotto\Monitoring\Tests\Double\UnavailableCache;
use Pierotto\Monitoring\Tests\HistoryTestCase;

#[Group('messenger')]
final class QueueCheckTest extends HistoryTestCase
{
    public function testAnyMessageInTheFailureTransportIsAFailure(): void
    {
        self::assertNull(new FailureTransportCheck('failed', $this->counter(0))->check()->failureReason);
        self::assertSame(
            'Failed messages in the transport "async": 2',
            new FailureTransportCheck('failed', $this->counter(2))->check()->failureReason,
        );
    }

    public function testLongQueueFailsOnlyWhenItLasts(): void
    {
        self::assertNull($this->checkLength(11)->failureReason);
        $this->mockClock->sleep(599);
        self::assertNull($this->checkLength(500)->failureReason);
        $this->mockClock->sleep(1);
        self::assertSame(
            'Messages in the transport "async": 12, the limit is 10, exceeded for 10 minutes.',
            $this->checkLength(12)->failureReason,
        );
    }

    public function testQueueBackAtTheLimitStartsAgain(): void
    {
        $this->checkLength(11);
        $this->mockClock->sleep(600);
        self::assertNull($this->checkLength(10)->failureReason);

        self::assertNull($this->checkLength(11)->failureReason);
    }

    public function testLostCacheOnlyStartsTheCountingAgain(): void
    {
        $this->checkLength(11);
        $this->mockClock->sleep(600);
        $this->cache->clear();

        self::assertNull($this->checkLength(11)->failureReason);
        $this->mockClock->sleep(600);
        self::assertNotNull($this->checkLength(11)->failureReason);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testUnavailableCacheDoesNotHideALongQueue(bool $isThrowing): void
    {
        $this->problemHistory = new ProblemHistory(new UnavailableCache($isThrowing), $this->systemClock);

        self::assertNull($this->checkLength(10)->failureReason);
        self::assertStringContainsString('The cache does not work', (string) $this->checkLength(11)->failureReason);
    }

    private function checkLength(int $count): CheckResult
    {
        return new QueueLengthCheck('queue.async', 10, 10, $this->counter($count), $this->problemHistory, $this->systemClock)->check();
    }

    private function counter(int $count): MessageCounter
    {
        return new MessageCounter('async', new CountingTransport($count));
    }
}
