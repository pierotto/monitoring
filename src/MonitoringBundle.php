<?php

declare(strict_types=1);

namespace Pierotto\Monitoring;

use Pierotto\Monitoring\Application\UseCase\RunChecksUseCase;
use Pierotto\Monitoring\Domain\Check\CheckInterface;
use Pierotto\Monitoring\Domain\Maintenance\MaintenanceInterface;
use Pierotto\Monitoring\Domain\Report\FailureReporterInterface;
use Pierotto\Monitoring\Domain\Report\SecretMaskerInterface;
use Pierotto\Monitoring\Infrastructure\Check\DatabaseCheck;
use Pierotto\Monitoring\Infrastructure\Check\FailureTransportCheck;
use Pierotto\Monitoring\Infrastructure\Check\HttpCheck;
use Pierotto\Monitoring\Infrastructure\Check\MessageCounter;
use Pierotto\Monitoring\Infrastructure\Check\QueueLengthCheck;
use Pierotto\Monitoring\Infrastructure\Check\ResponseTimeLimit;
use Pierotto\Monitoring\Infrastructure\Command\CheckCommand;
use Pierotto\Monitoring\Infrastructure\History\ProblemHistory;
use Pierotto\Monitoring\Infrastructure\Maintenance\MaintenanceFile;
use Pierotto\Monitoring\Infrastructure\Sentry\SecretMasker;
use Pierotto\Monitoring\Infrastructure\Sentry\SentryFailureReporter;
use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Infrastructure\Sentry\RequestDataMasker;
use Sentry\State\HubInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_locator;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @phpstan-type MonitoringConfig array{
 *     application: string|null,
 *     cache_pool: string,
 *     http: array<string, array{url: string, expected_status: int, timeout: float, slow_after: float}>,
 *     database: array<string, array{slow_after: float}>,
 *     queues: array{
 *         failure_transports: list<string>,
 *         transports: array<string, array{max_messages: int, for_minutes: int}>,
 *     },
 * }
 */
final class MonitoringBundle extends AbstractBundle
{
    private const string CHECK_TAG = 'monitoring.check';

    private const string NAME_ATTRIBUTE = 'check_name';

    /**
     * Set by resources/monitoring.sh.
     */
    private const string MAINTENANCE_FILE_VARIABLE = 'MONITORING_MAINTENANCE_FILE';

    private const string HTTP_CLIENT = 'monitoring.http_client';

    private const float MIN_SECONDS = 0.001;

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->stringNode('application')
                    ->info('Tells apart applications that report to the same Sentry project. Leave it out or empty when there is only one.')
                    ->example('%env(APP_NAME)%')
                    ->defaultNull()
                ->end()
                ->scalarNode('cache_pool')
                    ->info('Service id of a cache pool that lasts between two runs of the command, so neither APCu nor an array.')
                    ->defaultValue('cache.app')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('http')
                    ->info('Pages to load, by a name of your choice.')
                    ->normalizeKeys(false)
                    ->validate()
                        ->ifTrue(static fn (array $pages): bool => [] !== $pages && \array_is_list($pages))
                        ->thenInvalid('Each page needs a name, Sentry groups the failures by it.')
                    ->end()
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->beforeNormalization()->ifString()->then(static fn (string $url): array => ['url' => $url])->end()
                        ->children()
                            ->scalarNode('url')->isRequired()->cannotBeEmpty()->end()
                            ->integerNode('expected_status')
                                ->info('Redirects are not followed.')
                                ->defaultValue(200)
                            ->end()
                            ->floatNode('timeout')
                                ->info('Seconds for the whole response, a longer one is a failure at once.')
                                ->min(self::MIN_SECONDS)
                                ->defaultValue(10.0)
                            ->end()
                            ->floatNode('slow_after')
                                ->info('Seconds, a longer response is a failure when it happens three times in a row.')
                                ->min(self::MIN_SECONDS)
                                ->defaultValue(3.0)
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('database')
                    ->info('Doctrine connections, by their name.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('connection')
                    ->arrayPrototype()
                        ->children()
                            ->floatNode('slow_after')
                                ->info('Seconds, a longer response is a failure when it happens three times in a row.')
                                ->min(self::MIN_SECONDS)
                                ->defaultValue(1.0)
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('queues')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('failure_transports')
                            ->info('Messenger transports where any message is a failure.')
                            ->example(['failed'])
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->arrayNode('transports')
                            ->info('Messenger transports with a limit, by their name.')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('transport')
                            ->arrayPrototype()
                                ->children()
                                    ->integerNode('max_messages')->isRequired()->min(0)->end()
                                    ->integerNode('for_minutes')
                                        ->info('Minutes the limit has to be exceeded for.')
                                        ->isRequired()
                                        ->min(0)
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        /** @var MonitoringConfig $config */
        $builder->registerForAutoconfiguration(CheckInterface::class)->addTag(self::CHECK_TAG);

        $container->services()
            ->set(ProblemHistory::class)->args([service($config['cache_pool']), service(ClockInterface::class)])
            ->set(ResponseTimeLimit::class)->args([service(ProblemHistory::class)])
            // Not the client of the application, which may retry or answer from a cache.
            ->set(self::HTTP_CLIENT, HttpClientInterface::class)->factory([HttpClient::class, 'create'])
            ->set(SecretMasker::class)->args([service(RequestDataMasker::class)])
            ->alias(SecretMaskerInterface::class, SecretMasker::class)
            ->set(SentryFailureReporter::class)->args([service(HubInterface::class)->nullOnInvalid(), $config['application']])
            ->alias(FailureReporterInterface::class, SentryFailureReporter::class)
            ->set(MaintenanceFile::class)->args([
                \sprintf('%%env(default::%s)%%', self::MAINTENANCE_FILE_VARIABLE),
                service(ClockInterface::class),
            ])
            ->alias(MaintenanceInterface::class, MaintenanceFile::class)
            ->set(RunChecksUseCase::class)->args([
                tagged_locator(self::CHECK_TAG, self::NAME_ATTRIBUTE),
                service(SecretMaskerInterface::class),
                service(FailureReporterInterface::class),
                service(MaintenanceInterface::class),
            ])
            ->set(CheckCommand::class)->args([service(RunChecksUseCase::class)])->tag('console.command');

        $this->registerChecks($config, $container);
    }

    /**
     * @param MonitoringConfig $config
     */
    private function registerChecks(array $config, ContainerConfigurator $container): void
    {
        foreach ($config['http'] as $key => $page) {
            $this->registerCheck($container, HttpCheck::class, 'http.' . $key, [
                '$url' => $page['url'],
                '$expectedStatus' => $page['expected_status'],
                '$timeout' => $page['timeout'],
                '$slowAfter' => $page['slow_after'],
                '$httpClient' => service(self::HTTP_CLIENT),
                '$responseTimeLimit' => service(ResponseTimeLimit::class),
            ]);
        }

        foreach ($config['database'] as $connection => $database) {
            $this->registerCheck($container, DatabaseCheck::class, 'database.' . $connection, [
                '$slowAfter' => $database['slow_after'],
                '$connection' => service(\sprintf('doctrine.dbal.%s_connection', $connection)),
                '$responseTimeLimit' => service(ResponseTimeLimit::class),
            ]);
        }

        foreach ($config['queues']['failure_transports'] as $transport) {
            $this->registerCheck($container, FailureTransportCheck::class, 'failure_transport.' . $transport, [
                '$messageCounter' => $this->messageCounter($transport),
            ]);
        }

        foreach ($config['queues']['transports'] as $transport => $limit) {
            $this->registerCheck($container, QueueLengthCheck::class, 'queue.' . $transport, [
                '$maxMessages' => $limit['max_messages'],
                '$forMinutes' => $limit['for_minutes'],
                '$messageCounter' => $this->messageCounter($transport),
                '$problemHistory' => service(ProblemHistory::class),
                '$clock' => service(ClockInterface::class),
            ]);
        }
    }

    /**
     * @param class-string<CheckInterface> $class
     * @param array<string, mixed> $arguments
     */
    private function registerCheck(ContainerConfigurator $container, string $class, string $name, array $arguments): void
    {
        $container->services()
            ->set(self::CHECK_TAG . '.' . $name, $class)
            ->args(['$name' => $name, ...$arguments])
            ->tag(self::CHECK_TAG, [self::NAME_ATTRIBUTE => $name]);
    }

    private function messageCounter(string $transport): mixed
    {
        return inline_service(MessageCounter::class)->args([$transport, service('messenger.transport.' . $transport)]);
    }
}
