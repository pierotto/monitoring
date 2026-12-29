<?php

declare(strict_types=1);

namespace Pierotto\Monitoring\Tests;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Pierotto\Monitoring\MonitoringBundle;
use Pierotto\Monitoring\Tests\Double\RecordingTransport;
use Pierotto\Monitoring\Tests\Double\ThrowingBeforeSend;
use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Psr\Log\NullLogger;
use Sentry\SentryBundle\SentryBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $config of the bundle
     * @param list<class-string> $services of the application, registered the way it does it
     * @param array<string, mixed>|null $sentry null when SentryBundle is not registered
     * @param array<string, string> $transports of Messenger, by their name
     */
    public function __construct(
        private readonly array $config = [],
        private readonly array $services = [],
        private readonly ?array $sentry = ['dsn' => 'https://key@sentry.example.com/1', 'options' => ['transport' => RecordingTransport::class]],
        private readonly array $transports = [],
    ) {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new SymfonyCoreBundle();
        if (null !== $this->sentry) {
            yield new SentryBundle();
        }
        yield new MonitoringBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    public function getCacheDir(): string
    {
        return \sys_get_temp_dir() . '/monitoring/' . \hash('xxh128', \serialize([$this->config, $this->services, $this->sentry, $this->transports]));
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'cache' => ['pools' => ['test.cache' => ['adapter' => 'cache.adapter.array']]],
            ...([] === $this->transports ? [] : ['messenger' => ['transports' => $this->transports]]),
        ]);
        $container->extension('doctrine', ['dbal' => [
            'default_connection' => 'default',
            'connections' => [
                'default' => ['url' => 'sqlite:///:memory:'],
                'broken' => ['url' => 'mysql://user:db-secret@127.0.0.1:1/none?serverVersion=11.8.0-MariaDB'],
            ],
        ]]);
        if (null !== $this->sentry) {
            $container->extension('sentry', $this->sentry);
        }
        $container->extension('monitoring', ['cache_pool' => 'test.cache', ...$this->config]);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(RecordingTransport::class)->public();
        $services->set(ThrowingBeforeSend::class);
        foreach ($this->services as $service) {
            $services->set($service)->autowire()->autoconfigure();
        }
    }
}
