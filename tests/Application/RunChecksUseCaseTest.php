<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Application;

use PHPUnit\Framework\TestCase;
use Pierotto\Monitoring\Application\UseCase\RunChecksUseCase;
use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;
use Pierotto\Monitoring\Domain\Maintenance\MaintenanceInterface;
use Pierotto\Monitoring\Domain\Report\FailureReporterInterface;
use Pierotto\Monitoring\Domain\Report\SecretMaskerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class RunChecksUseCaseTest extends TestCase
{
    public function testNameIsKnownBeforeTheCheckIsCreatedAndRuns(): void
    {
        /** @var \ArrayObject<int, string> $steps */
        $steps = new \ArrayObject();
        $check = self::createStub(CheckInterface::class);
        $check->method('name')->willReturn('page');
        $check->method('check')->willReturnCallback(static function () use ($steps): CheckResult {
            $steps->append('run');

            return CheckResult::ok();
        });
        $runChecksUseCase = new RunChecksUseCase(
            new ServiceLocator(['page' => static function () use ($steps, $check): CheckInterface {
                $steps->append('create');

                return $check;
            }]),
            self::createStub(SecretMaskerInterface::class),
            self::createStub(FailureReporterInterface::class),
            self::createStub(MaintenanceInterface::class),
        );

        $outcomes = \iterator_to_array($runChecksUseCase->execute(static fn (string $name) => $steps->append('start ' . $name)));

        self::assertCount(1, $outcomes);
        self::assertSame(['start page', 'create', 'run'], $steps->getArrayCopy());
    }
}
