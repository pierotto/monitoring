<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Check;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Check\CheckResult;

final readonly class DatabaseCheck implements CheckInterface
{
    public function __construct(
        private string $name,
        private float $slowAfter,
        private Connection $connection,
        private ResponseTimeLimit $responseTimeLimit,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function check(): CheckResult
    {
        $start = \hrtime(true);

        try {
            $this->connection->fetchOne($this->connection->getDatabasePlatform()->getDummySelectSQL());
        } catch (DbalException $e) {
            $this->responseTimeLimit->forget($this->name);

            return CheckResult::failed('The database does not answer: ' . $e->getMessage());
        }

        return $this->responseTimeLimit->check($this->name, 'The database', (\hrtime(true) - $start) / 1e9, $this->slowAfter);
    }
}
