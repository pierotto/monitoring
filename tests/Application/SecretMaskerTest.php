<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests\Application;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\Monitoring\Application\Masker\SecretMasker;
use Pierotto\SymfonyCore\Infrastructure\Sentry\RequestDataMasker;

final class SecretMaskerTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function secrets(): iterable
    {
        yield 'DSN in a sentence' => ['No transport supports the DSN "amqp://user:s3cret@queue.example.com:5672/%2f/messages".'];
        yield 'DSN without a user' => ['redis://:s3cret@redis.example.com'];
        yield 'password that is not encoded' => ['Cannot connect to mysql://user:s3cret"/ #?s3cret@db.example.com/app'];
        yield 'second DSN' => ['Tried https://a.example.com and amqp://user:s3cret@queue.example.com'];
        yield 'parameter of a URL' => ['Could not resolve host for "https://www.example.com/?token=s3cret&page=1".'];
        yield 'DSN of PDO' => ['mysql:host=db.example.com;user=app;password=s3cret;port=3306'];
        yield 'JSON' => ['{"login": "app", "password": "s3cret with \'spaces\'"}'];
        yield 'header' => ['Authorization: Bearer s3cret'];
        yield 'environment variable' => ['APP_API_KEY=s3cret'];
    }

    #[DataProvider('secrets')]
    public function testSecretIsHidden(string $text): void
    {
        $masked = $this->mask($text);

        self::assertStringNotContainsString('s3cret', $masked);
        self::assertStringContainsString('[hidden]', $masked);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmless(): iterable
    {
        yield 'plain text' => ['The average is 12 s, the limit is 10 s.'];
        yield 'MySQL' => ["SQLSTATE[HY000] [1045] Access denied for user 'app'@'localhost' (using password: YES)"];
        yield 'URL' => ['Status 500 instead of 200 from https://www.example.com:8443/path?page=1'];
    }

    #[DataProvider('harmless')]
    public function testTheRestStays(string $text): void
    {
        self::assertSame($text, $this->mask($text));
    }

    public function testBrokenEncodingAndLongTextPass(): void
    {
        self::assertSame('a?b', $this->mask("a\xFFb"));
        self::assertLessThanOrEqual(1000, \mb_strlen($this->mask(\str_repeat('https://example.com ', 50_000))));
    }

    private function mask(string $text): string
    {
        return new SecretMasker(new RequestDataMasker())->mask($text);
    }
}
