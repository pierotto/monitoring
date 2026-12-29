<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Domain\Report;

interface SecretMaskerInterface
{
    /**
     * @param string $text may quote a DSN or a URL, such as the message of an exception
     */
    public function mask(string $text): string;
}
