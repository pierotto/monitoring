<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\Monitoring\MonitoringBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Yaml\Yaml;

final class ConfigurationTest extends TestCase
{
    public function testReadmeExample(): void
    {
        $readme = (string) \file_get_contents(\dirname(__DIR__) . '/README.md');
        self::assertSame(1, \preg_match('~```yaml\n(# config/packages/monitoring\.yaml\n.*?)```~s', $readme, $matches));
        $config = Yaml::parse($matches[1] ?? '');
        self::assertIsArray($config);
        self::assertIsArray($config['monitoring']);

        $container = $this->load($config['monitoring']);

        self::assertSame([
            'monitoring.check.http.homepage',
            'monitoring.check.http.api',
            'monitoring.check.database.default',
            'monitoring.check.failure_transport.failed',
            'monitoring.check.queue.async',
        ], \array_keys($container->findTaggedServiceIds('monitoring.check')));

        $expectedArguments = [
            'http.api' => ['$name' => 'http.api', '$url' => 'https://api.example.com/orders', '$expectedStatus' => 401, '$timeout' => 5.0, '$slowAfter' => 1.5],
            'database.default' => ['$name' => 'database.default', '$slowAfter' => 1.0],
            'queue.async' => ['$name' => 'queue.async', '$maxMessages' => 100, '$forMinutes' => 15],
        ];
        foreach ($expectedArguments as $name => $expected) {
            $arguments = $container->getDefinition('monitoring.check.' . $name)->getArguments();
            self::assertEquals($expected, \array_intersect_key($arguments, $expected));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function mistakes(): iterable
    {
        yield 'page without a name' => [['http' => ['https://www.example.com']]];
        yield 'page without a URL' => [['http' => ['page' => ['timeout' => 1]]]];
        yield 'no time for a page' => [['http' => ['page' => ['url' => 'https://www.example.com', 'timeout' => 0]]]];
        yield 'transport without a limit' => [['queues' => ['transports' => ['async' => null]]]];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('mistakes')]
    public function testMistake(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load($config);
    }

    /**
     * @param array<mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'test',
            'kernel.build_dir' => \sys_get_temp_dir(),
        ]));
        new MonitoringBundle()->getContainerExtension()?->load([$config], $container);

        return $container;
    }
}
