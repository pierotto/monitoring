<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Check;

use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

final readonly class MessageCounter
{
    private MessageCountAwareInterface $transport;

    public function __construct(
        public string $transportName,
        ReceiverInterface $transport,
    ) {
        if (!$transport instanceof MessageCountAwareInterface) {
            throw new InvalidArgumentException(\sprintf('The transport "%s" cannot be checked, "%s" does not implement "%s". Remove it from the configuration "monitoring.queues".', $transportName, $transport::class, MessageCountAwareInterface::class));
        }

        $this->transport = $transport;
    }

    public function count(): int
    {
        return $this->transport->getMessageCount();
    }
}
