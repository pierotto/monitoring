<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Infrastructure\Sentry;

use Pierotto\Monitoring\Domain\Report\SecretMaskerInterface;
use Pierotto\SymfonyCore\Domain\Utils\Strings;
use Pierotto\SymfonyCore\Infrastructure\Sentry\RequestDataMasker;

final readonly class SecretMasker implements SecretMaskerInterface
{
    private const int MAX_LENGTH = 1000;

    private const int MAX_BYTES_PER_CHARACTER = 4;

    /**
     * A URL lasts until the next one. A password that is not encoded may contain any character, so nothing
     * else tells where it ends.
     */
    private const string URL_START = '~(?<![a-z\d+.-])(?=[a-z][a-z\d+.-]{0,30}://)~i';

    private const string NAME = '~(?<![\w-])([\w-]++)["\']?\s*+(?:=>|=|:)\s*+~';

    /**
     * Without quotes it lasts until a space, too much hidden is better than too little. After a scheme such
     * as "Bearer" comes the secret itself. "using password: YES" of MySQL and what is already hidden stay.
     */
    private const string VALUE = '~\G(?!(?:YES|NO)\)|\[hidden\])'
        . '(?:"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|(?:(?:Basic|Bearer|Digest|Token)\s++)?\S++)~is';

    /**
     * RequestDataMasker compares whole words, because `author` is not `auth`. In a message of a library these
     * endings are written together: `dbpass`, `authtoken`.
     */
    private const string SECRET_ENDING = '~(?:pass|pwd|secret|token)$~Di';

    public function __construct(
        private RequestDataMasker $requestDataMasker,
    ) {
    }

    public function mask(string $text): string
    {
        $parts = \preg_split(self::URL_START, \mb_scrub($text, 'UTF-8'));
        if (false === $parts) {
            return RequestDataMasker::HIDDEN;
        }

        $masked = \implode('', \array_map(
            fn (string $part): string => \str_contains($part, '://') ? $this->requestDataMasker->maskUrl($part) : $part,
            $parts,
        ));

        return Strings::truncate($this->maskNamedValues($masked), self::MAX_LENGTH);
    }

    private function maskNamedValues(string $text): string
    {
        $masked = '';
        $offset = 0;
        // Nobody sees the rest.
        while (\strlen($masked) <= self::MAX_LENGTH * self::MAX_BYTES_PER_CHARACTER) {
            $found = \preg_match(self::NAME, $text, $matches, \PREG_OFFSET_CAPTURE, $offset);
            if (false === $found) {
                return $masked . RequestDataMasker::HIDDEN;
            }
            if (0 === $found) {
                return $masked . \substr($text, $offset);
            }

            $valueOffset = $matches[0][1] + \strlen($matches[0][0]);
            $masked .= \substr($text, $offset, $valueOffset - $offset);
            $offset = $valueOffset;

            if ($this->isSecret($matches[1][0]) && 1 === \preg_match(self::VALUE, $text, $value, 0, $offset)) {
                $masked .= RequestDataMasker::HIDDEN;
                $offset += \strlen($value[0]);
            }
        }

        return \mb_scrub($masked, 'UTF-8');
    }

    private function isSecret(string $name): bool
    {
        return 1 === \preg_match(self::SECRET_ENDING, $name)
            || RequestDataMasker::HIDDEN === $this->requestDataMasker->mask('any value', $name);
    }
}
