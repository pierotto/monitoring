<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Application\UseCase;

use Pierotto\Monitoring\Application\Dto\CheckOutcome;
use Pierotto\Monitoring\Application\Masker\SecretMasker;
use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;
use Pierotto\Monitoring\Domain\Report\FailureReporterInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

final readonly class RunChecksUseCase
{
    /**
     * @param ServiceProviderInterface<CheckInterface> $serviceProvider a locator, so a check that cannot be created
     *                                                                  does not take the others with it
     */
    public function __construct(
        private ServiceProviderInterface $serviceProvider,
        private SecretMasker $secretMasker,
        private FailureReporterInterface $failureReporter,
    ) {
    }

    /**
     * Each failure is reported before the next check starts, which may hang until the process is killed.
     *
     * @return iterable<CheckOutcome>
     */
    public function execute(): iterable
    {
        $usedNames = [];
        foreach (\array_keys($this->serviceProvider->getProvidedServices()) as $id) {
            $name = $id;

            try {
                $check = $this->serviceProvider->get($id);
                $name = $check->name();
                $result = isset($usedNames[$name])
                    ? CheckResult::failed('Another check has the same name, Sentry could not tell their failures apart.')
                    : $check->check();
            } catch (\Throwable $e) {
                $result = CheckResult::failed(\sprintf('%s: %s (%s:%d)', $e::class, $e->getMessage(), \basename($e->getFile()), $e->getLine()));
            }

            $usedNames[$name] = true;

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
