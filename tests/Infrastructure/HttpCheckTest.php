<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\Monitoring\Domain\Check\CheckResult;
use Pierotto\Monitoring\Infrastructure\Check\HttpCheck;
use Pierotto\Monitoring\Infrastructure\Check\ResponseTimeLimit;
use Pierotto\Monitoring\Tests\HistoryTestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

final class HttpCheckTest extends HistoryTestCase
{
    private const string SERVER = '127.0.0.1:8099';

    private static Process $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new Process(['php', '-S', self::SERVER, \dirname(__DIR__) . '/Fixture/page.php']);
        self::$server->start();
        self::$server->waitUntil(static fn (string $type, string $output): bool => \str_contains($output, 'started'));
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop(0);
    }

    /**
     * @return iterable<string, array{string, int, string|null}>
     */
    public static function statuses(): iterable
    {
        yield 'expected by default' => ['/ok', 200, null];
        yield 'another expected' => ['/unauthorized', 401, null];
        yield 'error' => ['/broken', 200, 'Status 500 instead of 200'];
        yield 'success where an error is expected' => ['/ok', 401, 'Status 200 instead of 401'];
        yield 'redirect to a working page' => ['/redirect', 200, 'Status 302 instead of 200'];
        yield 'expected redirect' => ['/redirect', 302, null];
    }

    #[DataProvider('statuses')]
    public function testStatus(string $path, int $expectedStatus, ?string $reason): void
    {
        $result = $this->check($path, expectedStatus: $expectedStatus);

        if (null === $reason) {
            self::assertNull($result->failureReason);
        } else {
            self::assertStringContainsString($reason, (string) $result->failureReason);
        }
    }

    public function testTimeoutFailsAtOnce(): void
    {
        $start = \hrtime(true);

        self::assertStringContainsString('within 0.2 s', (string) $this->check('/hanging', timeout: 0.2)->failureReason);
        self::assertLessThan(2.0, (\hrtime(true) - $start) / 1e9);

        // The server has a single process.
        self::tearDownAfterClass();
        self::setUpBeforeClass();
    }

    public function testRefusedConnectionFailsAtOnce(): void
    {
        self::assertNotNull($this->check('/', server: '127.0.0.1:1')->failureReason);
    }

    public function testSlowPageFailsOnTheThirdRunInARow(): void
    {
        self::assertNull($this->check('/slow', slowAfter: 0.1)->failureReason);
        self::assertNull($this->check('/slow', slowAfter: 0.1)->failureReason);
        self::assertStringContainsString('3 times in a row', (string) $this->check('/slow', slowAfter: 0.1)->failureReason);
        self::assertStringContainsString('4 times in a row', (string) $this->check('/slow', slowAfter: 0.1)->failureReason);
    }

    #[DataProvider('interruptions')]
    public function testAnythingElseThanSlowStartsTheCountingAgain(string $path): void
    {
        $this->check('/slow', slowAfter: 0.1);
        $this->check('/slow', slowAfter: 0.1);
        $this->check($path);

        self::assertNull($this->check('/slow', slowAfter: 0.1)->failureReason);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function interruptions(): iterable
    {
        yield 'fast page' => ['/ok'];
        yield 'wrong status' => ['/broken'];
    }

    private function check(string $path, int $expectedStatus = 200, float $timeout = 5.0, float $slowAfter = 4.0, string $server = self::SERVER): CheckResult
    {
        return new HttpCheck(
            'http.page',
            \sprintf('http://%s%s', $server, $path),
            $expectedStatus,
            $timeout,
            $slowAfter,
            HttpClient::create(),
            new ResponseTimeLimit($this->problemHistory),
        )->check();
    }
}
