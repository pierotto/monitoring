<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Application\UseCase;

use Pierotto\Monitoring\Application\Dto\CheckOutcome;
use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;
use Pierotto\Monitoring\Domain\Maintenance\MaintenanceInterface;
use Pierotto\Monitoring\Domain\Report\FailureReporterInterface;
use Pierotto\Monitoring\Domain\Report\SecretMaskerInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

final readonly class RunChecksUseCase
{
    /**
     * @param ServiceProviderInterface<CheckInterface> $serviceProvider a locator, so a check that cannot be created
     *                                                                  does not take the others with it
     */
    public function __construct(
        private ServiceProviderInterface $serviceProvider,
        private SecretMaskerInterface $secretMasker,
        private FailureReporterInterface $failureReporter,
        private MaintenanceInterface $maintenance,
    ) {
    }

    /**
     * Each failure is reported before the next check starts, which may hang until the process is killed.
     * Maintenance ends the run, whatever fails in it is expected.
     *
     * @param \Closure(string): void $onStart gets the name before the check starts
     *
     * @return iterable<CheckOutcome>
     */
    public function execute(\Closure $onStart): iterable
    {
        $usedNames = [];
        foreach (\array_keys($this->serviceProvider->getProvidedServices()) as $id) {
            $name = $id;
            $onStart($id);

            if ($this->maintenance->isInProgress()) {
                yield new CheckOutcome($name, isSkipped: true);

                break;
            }

            try {
                $check = $this->serviceProvider->get($id);
                $name = $check->name();
                $result = isset($usedNames[$name])
                    ? CheckResult::failed('Another check has the same name, Sentry could not tell their failures apart.')
                    : $check->check();
            } catch (\Throwable $e) {
                $result = CheckResult::failed(\sprintf('%s (%s, %s:%d)', $e->getMessage(), $e::class, \basename($e->getFile()), $e->getLine()));
            }

            $usedNames[$name] = true;

            // It may have started during the check and caused the failure.
            if (null !== $result->failureReason && $this->maintenance->isInProgress()) {
                yield new CheckOutcome($name, isSkipped: true);

                break;
            }

            yield $this->conclude($name, $result);
        }

        $this->failureReporter->flush();
    }

    private function conclude(string $name, CheckResult $result): CheckOutcome
    {
        if (null === $result->failureReason) {
            return new CheckOutcome($name);
        }

        $reason = $this->secretMasker->mask($result->failureReason);

        return new CheckOutcome($name, $reason, $this->failureReporter->report($name, $reason));
    }
}
