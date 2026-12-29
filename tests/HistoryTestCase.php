<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests;

use PHPUnit\Framework\TestCase;
use Pierotto\Monitoring\Infrastructure\History\ProblemHistory;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

abstract class HistoryTestCase extends TestCase
{
    protected MockClock $mockClock;

    protected SystemClock $systemClock;

    protected ArrayAdapter $cache;

    protected ProblemHistory $problemHistory;

    protected function setUp(): void
    {
        $this->mockClock = new MockClock('2027-01-01 12:00:00');
        $this->systemClock = new SystemClock($this->mockClock);
        $this->cache = new ArrayAdapter();
        $this->problemHistory = new ProblemHistory($this->cache, $this->systemClock);
    }
}
