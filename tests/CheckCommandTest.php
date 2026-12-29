<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Pierotto\Monitoring\Tests\Double\DeployStartsCheck;
use Pierotto\Monitoring\Tests\Double\FailingCheck;
use Pierotto\Monitoring\Tests\Double\PassingCheck;
use Pierotto\Monitoring\Tests\Double\PreviousFailureIsSentCheck;
use Pierotto\Monitoring\Tests\Double\RecordingTransport;
use Pierotto\Monitoring\Tests\Double\SameNameCheck;
use Pierotto\Monitoring\Tests\Double\ThrowingBeforeSend;
use Pierotto\Monitoring\Tests\Double\ThrowingCheck;
use Pierotto\Monitoring\Tests\Double\UncreatableCheck;
use Sentry\Event;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\Filesystem\Filesystem;

final class CheckCommandTest extends TestCase
{
    private ?TestKernel $testKernel = null;

    private ?string $maintenanceFile = null;

    /** @var callable|null */
    private mixed $errorHandler;

    /** @var callable|null */
    private mixed $exceptionHandler;

    protected function setUp(): void
    {
        $this->errorHandler = \get_error_handler();
        $this->exceptionHandler = \get_exception_handler();
    }

    protected function tearDown(): void
    {
        $this->testKernel?->shutdown();
        while (\get_exception_handler() !== $this->exceptionHandler) {
            \restore_exception_handler();
        }
        while (\get_error_handler() !== $this->errorHandler) {
            \restore_error_handler();
        }
        unset($_ENV['PAGE_URL'], $_ENV['PAGE_TIMEOUT'], $_ENV['SHOP_NAME']);
        if (null !== $this->maintenanceFile) {
            new Filesystem()->remove($this->maintenanceFile);
            \putenv('MONITORING_MAINTENANCE_FILE');
        }
    }

    public function testPassingChecks(): void
    {
        $tester = $this->runCommand(new TestKernel(['database' => ['default' => null]], [PassingCheck::class]));

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('database.default', $tester->getDisplay());
        self::assertStringContainsString('PassingCheck ... OK', $tester->getDisplay());
        self::assertSame([], $this->events());
    }

    public function testEachFailureIsReportedAndDoesNotStopTheOthers(): void
    {
        $tester = $this->runCommand(new TestKernel(
            ['database' => ['broken' => null]],
            [UncreatableCheck::class, ThrowingCheck::class, FailingCheck::class, PassingCheck::class],
        ));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('PassingCheck ... OK', $tester->getDisplay());
        self::assertEqualsCanonicalizing(
            [['monitoring', 'database.broken'], ['monitoring', UncreatableCheck::class], ['monitoring', 'throwing'], ['monitoring', 'failing']],
            \array_map(static fn (Event $event): array => $event->getFingerprint(), $this->events()),
        );
        self::assertSame(4, $this->transport()->flushedEvents);
        self::assertStringContainsString(
            'failing: The average is 12 s, the limit is 10 s.',
            \implode("\n", \array_map(static fn (Event $event): string => (string) $event->getMessage(), $this->events())),
        );
        self::assertStringContainsString('No configuration (RuntimeException, UncreatableCheck.php:', $tester->getDisplay());
        foreach (['amqp-secret', 'db-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $tester->getDisplay());
            self::assertStringNotContainsString($secret, \serialize($this->events()));
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, non-empty-string, string|null}>
     */
    public static function applications(): iterable
    {
        yield 'one application' => ['first', ['monitoring', 'first', 'failing'], '[first] failing: The', 'first'];
        yield 'another one' => ['second', ['monitoring', 'second', 'failing'], '[second] failing: The', 'second'];
        yield 'broken encoding' => ["caf\xE9", ['monitoring', 'caf?', 'failing'], '[caf?] failing: The', 'caf?'];
        yield 'empty' => ['', ['monitoring', 'failing'], 'failing: The', null];
        yield 'blank' => [' ', ['monitoring', 'failing'], 'failing: The', null];
    }

    /**
     * @param list<string> $fingerprint
     * @param non-empty-string $title
     */
    #[DataProvider('applications')]
    public function testApplicationFromTheEnvironmentTellsTheIssuesApart(string $application, array $fingerprint, string $title, ?string $tag): void
    {
        $_ENV['SHOP_NAME'] = $application;

        $tester = $this->runCommand(new TestKernel(['application' => '%env(SHOP_NAME)%'], [FailingCheck::class]));

        self::assertCount(1, $this->events());
        $event = $this->events()[0];
        self::assertSame($fingerprint, $event->getFingerprint());
        self::assertStringStartsWith($title, (string) $event->getMessage());
        self::assertSame($tag, $event->getTags()['monitoring.application'] ?? null);
        self::assertSame('failing', $event->getTags()['monitoring.check'] ?? null);
        self::assertStringContainsString("\nFAILED failing: The", $tester->getDisplay());
    }

    public function testValuesFromTheEnvironment(): void
    {
        $_ENV['PAGE_URL'] = 'http://127.0.0.1:1/?token=page-secret';
        $_ENV['PAGE_TIMEOUT'] = '0.5';

        $display = $this->runCommand(new TestKernel(['http' => ['page' => [
            'url' => '%env(PAGE_URL)%',
            'timeout' => '%env(float:PAGE_TIMEOUT)%',
        ]]]))->getDisplay();

        self::assertStringContainsString('http.page: No complete answer within 0.5 s', $display);
        self::assertStringNotContainsString('page-secret', $display);
    }

    public function testFailureIsSentBeforeTheNextCheckStarts(): void
    {
        $this->runCommand(new TestKernel([], [FailingCheck::class, PreviousFailureIsSentCheck::class]));

        self::assertCount(1, $this->events());
    }

    public function testNameIsPrintedBeforeTheCheckStarts(): void
    {
        $display = $this->runCommand(new TestKernel([], [PassingCheck::class]))->getDisplay();

        self::assertSame(PassingCheck::class . " ... OK\n", $display);
    }

    public function testMaintenanceSkipsAllChecks(): void
    {
        \touch($this->maintenanceFile());

        $tester = $this->runCommand(new TestKernel([], [PassingCheck::class, FailingCheck::class]));

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('PassingCheck ... SKIPPED', $tester->getDisplay());
        self::assertStringNotContainsString('FailingCheck', $tester->getDisplay());
        self::assertSame([], $this->events());
    }

    public function testFailureCausedByADeployThatStartedDuringTheCheckIsNotReported(): void
    {
        $this->maintenanceFile();

        $tester = $this->runCommand(new TestKernel([], [DeployStartsCheck::class, FailingCheck::class]));

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame([], $this->events());
        self::assertStringNotContainsString('FailingCheck', $tester->getDisplay());
    }

    public function testFailureBeforeTheDeployStaysReported(): void
    {
        $this->maintenanceFile();

        $tester = $this->runCommand(new TestKernel([], [FailingCheck::class, DeployStartsCheck::class]));

        self::assertSame(1, $tester->getStatusCode());
        self::assertCount(1, $this->events());
        self::assertSame(1, $this->transport()->flushedEvents);
    }

    public function testFileOfAFailedDeployHidesNothing(): void
    {
        \touch($this->maintenanceFile(), \time() - 901);

        $tester = $this->runCommand(new TestKernel([], [FailingCheck::class]));

        self::assertSame(1, $tester->getStatusCode());
        self::assertCount(1, $this->events());
    }

    public function testNameUsedTwiceIsAFailure(): void
    {
        $tester = $this->runCommand(new TestKernel([], [PassingCheck::class, SameNameCheck::class]));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Another check has the same name', $tester->getDisplay());
    }

    public function testNothingConfiguredIsAFailure(): void
    {
        self::assertSame(1, $this->runCommand(new TestKernel())->getStatusCode());
    }

    public function testQuietPrintsOnlyFailures(): void
    {
        $tester = $this->runCommand(new TestKernel([], [FailingCheck::class, PassingCheck::class]), OutputInterface::VERBOSITY_QUIET);

        self::assertStringContainsString('failing', $tester->getDisplay());
        self::assertStringNotContainsString('PassingCheck', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function unusableSentry(): iterable
    {
        yield 'bundle not registered' => [null];
        yield 'no DSN' => [['dsn' => null]];
        yield 'nobody answers' => [['dsn' => 'http://key@127.0.0.1:1/1']];
        yield 'callback of the application throws' => [['dsn' => 'http://key@127.0.0.1:1/1', 'options' => ['before_send' => ThrowingBeforeSend::class]]];
    }

    /**
     * @param array<string, mixed>|null $sentry
     */
    #[DataProvider('unusableSentry')]
    public function testFailureIsSeenWithoutSentry(?array $sentry): void
    {
        $tester = $this->runCommand(new TestKernel([], [FailingCheck::class], $sentry));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('The average is 12 s', $tester->getDisplay());
        self::assertStringContainsString('Not sent to Sentry: 1', $tester->getDisplay());
    }

    #[Group('messenger')]
    public function testQueues(): void
    {
        $tester = $this->runCommand(new TestKernel(
            ['queues' => ['failure_transports' => ['failed'], 'transports' => ['async' => ['max_messages' => 10, 'for_minutes' => 5]]]],
            transports: ['failed' => 'doctrine://default?queue_name=failed', 'async' => 'doctrine://default'],
        ));

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('failure_transport.failed', $tester->getDisplay());
        self::assertStringContainsString('queue.async', $tester->getDisplay());
    }

    #[Group('messenger')]
    public function testTransportThatCannotCountIsAFailure(): void
    {
        $tester = $this->runCommand(new TestKernel(
            ['queues' => ['failure_transports' => ['failed']]],
            [PassingCheck::class],
            transports: ['failed' => 'sync://'],
        ));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('The transport "failed" cannot be checked', $tester->getDisplay());
        self::assertStringContainsString('PassingCheck ... OK', $tester->getDisplay());
    }

    public function testUnknownTransportDoesNotCompile(): void
    {
        $this->expectException(ServiceNotFoundException::class);
        $this->expectExceptionMessage('messenger.transport.failed');

        $this->runCommand(new TestKernel(['queues' => ['failure_transports' => ['failed']]]));
    }

    private function maintenanceFile(): string
    {
        $this->maintenanceFile = \sys_get_temp_dir() . '/monitoring-maintenance-' . \bin2hex(\random_bytes(6));
        \putenv('MONITORING_MAINTENANCE_FILE=' . $this->maintenanceFile);

        return $this->maintenanceFile;
    }

    private function runCommand(TestKernel $testKernel, int $verbosity = OutputInterface::VERBOSITY_NORMAL): ApplicationTester
    {
        $this->testKernel = $testKernel;
        $application = new Application($testKernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'monitoring:check'], ['verbosity' => $verbosity]);

        return $tester;
    }

    private function transport(): RecordingTransport
    {
        $transport = $this->testKernel?->getContainer()->get(RecordingTransport::class);
        self::assertInstanceOf(RecordingTransport::class, $transport);

        return $transport;
    }

    /**
     * @return list<Event>
     */
    private function events(): array
    {
        return $this->transport()->events;
    }
}
