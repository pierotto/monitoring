<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Command;

use Pierotto\Monitoring\Application\UseCase\RunChecksUseCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'monitoring:check',
    description: 'Runs all checks of the application and reports the failures to Sentry',
)]
final class CheckCommand extends Command
{
    public function __construct(
        private readonly RunChecksUseCase $runChecksUseCase,
    ) {
        parent::__construct();
    }

    /**
     * Failures are printed with --quiet too.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $total = $failed = $unreported = 0;
        // When the process is killed, the last name is the check that hangs.
        $onStart = static fn (string $name) => $output->write(OutputFormatter::escape($name) . ' ... ');
        foreach ($this->runChecksUseCase->execute($onStart) as $outcome) {
            ++$total;
            if ($outcome->isSkipped) {
                $output->writeln('<comment>SKIPPED</comment> with the rest, maintenance is in progress');

                continue;
            }

            if (null === $outcome->failureReason) {
                $output->writeln('<info>OK</info>');

                continue;
            }

            ++$failed;
            $unreported += $outcome->isReported ? 0 : 1;
            $output->writeln('');
            $output->writeln(\sprintf('<error>FAILED</error> %s: %s', OutputFormatter::escape($outcome->checkName), OutputFormatter::escape($outcome->failureReason)), OutputInterface::VERBOSITY_QUIET);
        }

        if (0 === $total) {
            $output->writeln('<error>No check is configured.</error>', OutputInterface::VERBOSITY_QUIET);

            return self::FAILURE;
        }

        if ($unreported > 0) {
            $output->writeln(\sprintf('<error>Not sent to Sentry: %d. It is not configured or did not answer.</error>', $unreported), OutputInterface::VERBOSITY_QUIET);
        }

        return 0 === $failed ? self::SUCCESS : self::FAILURE;
    }
}
