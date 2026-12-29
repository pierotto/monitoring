<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Double;

use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class CountingTransport extends InMemoryTransport implements MessageCountAwareInterface
{
    public function __construct(
        private readonly int $count,
    ) {
        parent::__construct();
    }

    public function getMessageCount(): int
    {
        return $this->count;
    }
}
