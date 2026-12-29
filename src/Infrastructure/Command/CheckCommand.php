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
     * Failures are printed with --quiet too, cron needs only them.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $total = $failed = $unreported = 0;
        foreach ($this->runChecksUseCase->execute() as $outcome) {
            ++$total;
            $name = OutputFormatter::escape($outcome->checkName);
            if (null === $outcome->failureReason) {
                $output->writeln(\sprintf('<info>OK</info>     %s', $name));

                continue;
            }

            ++$failed;
            $unreported += $outcome->isReported ? 0 : 1;
            $output->writeln(\sprintf('<error>FAILED</error> %s: %s', $name, OutputFormatter::escape($outcome->failureReason)), OutputInterface::VERBOSITY_QUIET);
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
