<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Infrastructure;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Pierotto\Monitoring\Infrastructure\Maintenance\MaintenanceFile;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class MaintenanceFileTest extends TestCase
{
    private string $path;

    private MockClock $mockClock;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->path = $this->filesystem->tempnam(\sys_get_temp_dir(), 'maintenance');
        $this->mockClock = new MockClock('2027-01-01 12:00:00');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->path);
    }

    #[TestWith([0, true])]
    #[TestWith([899, true])]
    #[TestWith([900, false])]
    #[TestWith([-1, false])]
    public function testAgeOfTheFile(int $age, bool $isInProgress): void
    {
        $this->filesystem->touch($this->path, $this->mockClock->now()->getTimestamp() - $age);

        self::assertSame($isInProgress, $this->maintenanceFile($this->path)->isInProgress());
    }

    public function testChangeDuringTheRunIsSeen(): void
    {
        $maintenanceFile = $this->maintenanceFile($this->path);
        $this->filesystem->touch($this->path, $this->mockClock->now()->getTimestamp() - 900);
        self::assertFalse($maintenanceFile->isInProgress());

        $this->filesystem->touch($this->path, $this->mockClock->now()->getTimestamp());
        self::assertTrue($maintenanceFile->isInProgress());

        $this->filesystem->remove($this->path);
        self::assertFalse($maintenanceFile->isInProgress());
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['/nowhere/maintenance'])]
    #[TestWith([__DIR__])]
    public function testNoFileIsNoMaintenance(?string $path): void
    {
        self::assertFalse($this->maintenanceFile($path)->isInProgress());
    }

    private function maintenanceFile(?string $path): MaintenanceFile
    {
        return new MaintenanceFile($path, new SystemClock($this->mockClock));
    }
}
