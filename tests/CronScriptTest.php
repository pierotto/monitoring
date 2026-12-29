<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class CronScriptTest extends TestCase
{
    private const string MONITOR_URL = 'https://o1.ingest.sentry.io/api/1/cron/checks/public-key/';

    private const string FAKE_PHP = <<<'SH'
        #!/bin/sh
        echo "$(basename "$PWD") $*" >> "$LOG_DIR/php"
        echo "$MONITORING_MAINTENANCE_FILE" >> "$LOG_DIR/maintenance"
        cat > /dev/null
        . ./behaviour
        SH;

    private const string FAKE_CURL = <<<'SH'
        #!/bin/sh
        echo "$*" >> "$LOG_DIR/curl-arguments"
        cat >> "$LOG_DIR/curl-config"
        exit "${CURL_EXIT_CODE:-0}"
        SH;

    private string $directory;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->directory = \sys_get_temp_dir() . '/monitoring-cron-' . \bin2hex(\random_bytes(6));
        $this->filesystem->mkdir([$this->directory . '/config', $this->directory . '/log']);
        foreach (['php' => self::FAKE_PHP, 'curl' => self::FAKE_CURL] as $name => $script) {
            $this->filesystem->dumpFile($this->directory . '/bin/' . $name, $script . "\n");
            $this->filesystem->chmod($this->directory . '/bin/' . $name, 0o755);
        }
        $this->filesystem->dumpFile($this->directory . '/config/monitor-url', self::MONITOR_URL . "\n");
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
    }

    public function testSuccessIsReportedOnceAndNothingIsPrinted(): void
    {
        $this->applications(['first' => 'echo "passing ... OK"; exit 0', 'second app' => 'exit 0']);

        $process = $this->runScript();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getOutput() . $process->getErrorOutput());
        self::assertSame("first bin/console monitoring:check --no-interaction\nsecond app bin/console monitoring:check --no-interaction\n", $this->log('php'));
        self::assertSame('url = "' . self::MONITOR_URL . "?status=ok\"\n", $this->log('curl-config'));
        self::assertStringNotContainsString('public-key', $this->log('curl-arguments'));
        self::assertStringContainsString('--max-time', $this->log('curl-arguments'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failures(): iterable
    {
        yield 'failed check' => ['echo "FAILED http.homepage"; exit 1', 'FAILED http.homepage'];
        yield 'console that does not start' => ['exit 255', 'ended with the code 255'];
        yield 'application that hangs' => ['printf "database.default ... "; sleep 30', "database.default ... \n"];
        yield 'time limit' => ['sleep 30', 'did not finish in 1 s'];
        yield 'killed process' => ['kill -9 $$', 'were killed'];
    }

    #[DataProvider('failures')]
    public function testFailureIsReportedAndTheOthersStillRun(string $behaviour, string $message): void
    {
        $this->applications(['first' => $behaviour, 'second' => 'exit 0']);

        $process = $this->runScript();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString($message, $process->getOutput() . $process->getErrorOutput());
        self::assertStringContainsString('second bin/console', $this->log('php'));
        self::assertSame('url = "' . self::MONITOR_URL . "?status=error\"\n", $this->log('curl-config'));
    }

    public function testOutputIsNotLostWithoutATemporaryFile(): void
    {
        $this->applications(['first' => 'echo "No space left on device"; exit 255']);

        $process = $this->runScript(['TMPDIR' => '/nowhere']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('No space left on device', $process->getOutput());
        self::assertStringContainsString('status=error', $this->log('curl-config'));
    }

    public function testMissingApplicationIsAFailure(): void
    {
        $this->applications(['second' => 'exit 0']);
        $this->filesystem->dumpFile($this->directory . '/config/applications', "/nowhere\n" . $this->directory . '/second');

        self::assertSame(1, $this->runScript()->getExitCode());
        self::assertStringContainsString('second bin/console', $this->log('php'));
        self::assertStringContainsString('status=error', $this->log('curl-config'));
    }

    public function testCommentsAndBlankLinesAreSkipped(): void
    {
        $this->applications(['first' => 'exit 0']);
        $this->filesystem->appendToFile($this->directory . '/config/applications', "\n  # /srv/old\n\n");

        self::assertSame(0, $this->runScript()->getExitCode());
        self::assertSame(1, \substr_count($this->log('php'), "\n"));
    }

    public function testNoApplicationsAreAFailure(): void
    {
        self::assertSame(1, $this->runScript()->getExitCode());
        self::assertStringContainsString('status=error', $this->log('curl-config'));

        $this->filesystem->dumpFile($this->directory . '/config/applications', "# nothing\n");

        self::assertSame(1, $this->runScript()->getExitCode());
        self::assertStringNotContainsString('status=ok', $this->log('curl-config'));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function monitorUrls(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'with an option of curl' => ['https://public-key.example.com/"' . "\t" . 'output="x'];
        yield 'with a status' => [self::MONITOR_URL . '?status=in_progress'];
    }

    #[DataProvider('monitorUrls')]
    public function testUnusableMonitorUrlIsAFailureAndIsNotPrinted(?string $monitorUrl): void
    {
        $this->applications(['first' => 'exit 0']);
        $this->filesystem->remove($this->directory . '/config/monitor-url');
        if (null !== $monitorUrl) {
            $this->filesystem->dumpFile($this->directory . '/config/monitor-url', $monitorUrl);
        }

        $process = $this->runScript();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('monitor-url', $process->getErrorOutput());
        self::assertStringNotContainsString('public-key', $process->getErrorOutput());
        self::assertSame('', $this->log('curl-config'));
        self::assertStringContainsString('first bin/console', $this->log('php'));
    }

    public function testFailedReportIsAFailureAndDoesNotPrintTheUrl(): void
    {
        $this->applications(['first' => 'exit 0']);

        $process = $this->runScript(['CURL_EXIT_CODE' => '28']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('curl ended with the code 28', $process->getErrorOutput());
        self::assertStringNotContainsString('public-key', $process->getErrorOutput());
    }

    public function testSecondRunIsSkippedWhileTheFirstOneLasts(): void
    {
        $this->applications(['first' => 'touch "$LOG_DIR/started"; sleep 2']);

        $first = $this->script(['MONITORING_TIME_LIMIT' => '10']);
        $first->start();
        while (!$this->filesystem->exists($this->directory . '/log/started')) {
            \usleep(10_000);
        }
        $second = $this->runScript();
        $first->wait();

        self::assertSame(0, $first->getExitCode());
        self::assertSame(1, $second->getExitCode());
        self::assertStringContainsString('The previous run has not finished', $second->getErrorOutput());
        self::assertSame(1, \substr_count($this->log('php'), "\n"));
        self::assertSame(1, \substr_count($this->log('curl-config'), "\n"));
    }

    public function testProcessLeftBehindDoesNotBlockTheNextRun(): void
    {
        $this->applications(['first' => 'setsid sleep 5 > /dev/null 2>&1 & exit 0']);

        $this->runScript();

        self::assertSame(0, $this->runScript()->getExitCode());
    }

    #[TestWith([0])]
    #[TestWith([-890])]
    public function testApplicationInMaintenanceIsSkippedQuietly(int $changed): void
    {
        $this->applications(['first app' => 'exit 1'], ' | public/deploy flag');
        $this->filesystem->mkdir($this->directory . '/first app/public');
        $this->filesystem->touch($this->directory . '/first app/public/deploy flag', \time() + $changed);

        $process = $this->runScript();

        self::assertSame(0, $process->getExitCode());
        self::assertSame('', $process->getOutput() . $process->getErrorOutput());
        self::assertSame('', $this->log('php'));
        self::assertStringContainsString('status=ok', $this->log('curl-config'));
    }

    public function testOnlyTheApplicationInMaintenanceIsSkipped(): void
    {
        $this->applications(['first' => 'exit 1', 'second' => 'exit 1'], ' | flag');
        $this->filesystem->dumpFile($this->directory . '/first/flag', '');

        self::assertSame(1, $this->runScript()->getExitCode());
        self::assertSame("second bin/console monitoring:check --no-interaction\n", $this->log('php'));
        self::assertStringContainsString('status=error', $this->log('curl-config'));
    }

    #[TestWith([-901])]
    #[TestWith([60])]
    #[TestWith([null])]
    public function testFileThatIsOldFromTheFutureOrMissingHidesNothing(?int $changed): void
    {
        $this->applications(['first' => 'exit 1'], ' | flag');
        if (null !== $changed) {
            $this->filesystem->touch($this->directory . '/first/flag', \time() + $changed);
        }

        self::assertSame(1, $this->runScript()->getExitCode());
        self::assertSame($this->directory . "/first/flag\n", $this->log('maintenance'));
        self::assertStringContainsString('status=error', $this->log('curl-config'));
    }

    public function testDirectoryIsNotAMaintenanceFile(): void
    {
        $this->applications(['first' => 'exit 1'], ' | cache');
        $this->filesystem->mkdir($this->directory . '/first/cache');

        self::assertSame(1, $this->runScript()->getExitCode());
    }

    #[TestWith(['touch flag; exit 255'])]
    #[TestWith(['touch flag; sleep 30'])]
    public function testConsoleBrokenByADeployThatHasJustStartedIsNotAFailure(string $behaviour): void
    {
        $this->applications(['first' => $behaviour], ' | flag');

        $process = $this->runScript();

        self::assertSame(0, $process->getExitCode());
        self::assertSame('', $process->getOutput() . $process->getErrorOutput());
        self::assertStringContainsString('status=ok', $this->log('curl-config'));
    }

    public function testVariableOfTheCallerDoesNotReachAnApplicationWithoutAFile(): void
    {
        $this->applications(['first' => 'exit 0']);

        self::assertSame(0, $this->runScript(['MONITORING_MAINTENANCE_FILE' => '/tmp'])->getExitCode());
        self::assertSame("\n", $this->log('maintenance'));
    }

    /**
     * @param array<string, string> $behaviours of the console, by the name of the application
     */
    private function applications(array $behaviours, string $suffix = ''): void
    {
        $directories = [];
        foreach ($behaviours as $name => $behaviour) {
            $directory = $this->directory . '/' . $name;
            $directories[] = $directory . $suffix;
            $this->filesystem->dumpFile($directory . '/behaviour', $behaviour . "\n");
        }
        $this->filesystem->dumpFile($this->directory . '/config/applications', \implode("\n", $directories));
    }

    /**
     * @param array<string, string> $environment
     */
    private function runScript(array $environment = []): Process
    {
        $process = $this->script($environment);
        $process->run();

        return $process;
    }

    /**
     * @param array<string, string> $environment
     */
    private function script(array $environment): Process
    {
        return new Process([\dirname(__DIR__) . '/resources/monitoring.sh'], env: [
            'PATH' => $this->directory . '/bin:/usr/bin:/bin',
            'LOG_DIR' => $this->directory . '/log',
            'MONITORING_CONFIG_DIR' => $this->directory . '/config',
            'MONITORING_TIME_LIMIT' => '1',
            ...$environment,
        ]);
    }

    private function log(string $name): string
    {
        $file = $this->directory . '/log/' . $name;

        return $this->filesystem->exists($file) ? $this->filesystem->readFile($file) : '';
    }
}
