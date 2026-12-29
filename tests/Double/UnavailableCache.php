<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Pools of Symfony only log an error, others throw it.
 */
final class UnavailableCache extends ArrayAdapter
{
    public function __construct(
        private readonly bool $isThrowing,
    ) {
        parent::__construct();
    }

    public function save(CacheItemInterface $item): bool
    {
        $this->fail();

        return false;
    }

    public function deleteItem(mixed $key): bool
    {
        $this->fail();

        return false;
    }

    private function fail(): void
    {
        if ($this->isThrowing) {
            throw new \RuntimeException('Connection refused');
        }
    }
}
