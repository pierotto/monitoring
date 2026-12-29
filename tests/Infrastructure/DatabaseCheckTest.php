<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Infrastructure;

use Doctrine\DBAL\DriverManager;
use Pierotto\Monitoring\Infrastructure\Check\DatabaseCheck;
use Pierotto\Monitoring\Infrastructure\Check\ResponseTimeLimit;
use Pierotto\Monitoring\Tests\HistoryTestCase;

final class DatabaseCheckTest extends HistoryTestCase
{
    public function testSlowDatabaseFailsOnTheThirdRunInARow(): void
    {
        $databaseCheck = new DatabaseCheck(
            'database.default',
            0.0,
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            new ResponseTimeLimit($this->problemHistory),
        );

        self::assertNull($databaseCheck->check()->failureReason);
        self::assertNull($databaseCheck->check()->failureReason);
        self::assertStringContainsString('3 times in a row', (string) $databaseCheck->check()->failureReason);
    }
}
