<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Application\Masker;

use Pierotto\SymfonyCore\Domain\Utils\Strings;
use Pierotto\SymfonyCore\Infrastructure\Sentry\RequestDataMasker;

/**
 * Hides passwords and tokens in a text that may quote a DSN or a URL, such as the message of an exception.
 */
final readonly class SecretMasker
{
    private const int MAX_LENGTH = 1000;

    /**
     * A URL lasts until the next one. A password that is not encoded may contain any character, so nothing
     * else tells where it ends.
     */
    private const string URL_START = '~(?<![a-z\d+.-])(?=[a-z][a-z\d+.-]{0,30}://)~i';

    /**
     * "using password: YES" of MySQL stays, it says what is wrong and gives nothing away.
     */
    private const string NAMED_SECRET = '~((?:pass|password|passwd|pwd|secret|token|api[_-]?key|authorization)["\']?\s*(?:=>|=|:)\s*)'
        . '(?!(?:YES|NO)\b)(?:(?:Basic|Bearer)\s++)?(?:"[^"]*+"|\'[^\']*+\'|[^\s,;&)\]}"\']++)~i';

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
        $masked = \preg_replace(self::NAMED_SECRET, '$1' . RequestDataMasker::HIDDEN, $masked) ?? RequestDataMasker::HIDDEN;

        return Strings::truncate($masked, self::MAX_LENGTH);
    }
}
