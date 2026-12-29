<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Sentry;

use Pierotto\Monitoring\Domain\Report\FailureReporterInterface;
use Sentry\Event;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Sentry\State\Scope;

final readonly class SentryFailureReporter implements FailureReporterInterface
{
    /**
     * @param HubInterface|null $hub null when the application does not register SentryBundle in this environment
     */
    public function __construct(
        private ?HubInterface $hub,
    ) {
    }

    public function report(string $checkName, string $reason): bool
    {
        // The SDK returns an id even for an event it skipped because there is no DSN.
        $hub = $this->hub;
        if (null === $hub || null === $hub->getClient()?->getOptions()->getDsn()) {
            return false;
        }

        $event = Event::createEvent();
        $event->setLevel(Severity::error());
        $event->setMessage(\sprintf('%s: %s', $checkName, $reason));
        $event->setFingerprint(['monitoring', $checkName]);
        $event->setTag('monitoring.check', $checkName);

        try {
            return null !== $hub->withScope(static function (Scope $scope) use ($hub, $event) {
                // Log records of the libraries, which may quote a DSN.
                $scope->clearBreadcrumbs();

                return $hub->captureEvent($event);
            });
        } catch (\Throwable) {
            return false;
        }
    }

    public function flush(): void
    {
        try {
            $this->hub?->getClient()?->flush();
        } catch (\Throwable) {
            // The outcome of each report is already known, and the exit code does not depend on Sentry.
        }
    }
}
