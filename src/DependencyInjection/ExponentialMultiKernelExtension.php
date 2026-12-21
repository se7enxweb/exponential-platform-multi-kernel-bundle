<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\DependencyInjection;

use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Console\ConfigFile;
use Exponential\MultiKernel\Console\KernelAddCommand;
use Exponential\MultiKernel\Console\KernelDoctorCommand;
use Exponential\MultiKernel\Console\KernelListCommand;
use Exponential\MultiKernel\Console\PlanWriter;
use Exponential\MultiKernel\Console\RouteAddCommand;
use Exponential\MultiKernel\Console\RouteExportCommand;
use Exponential\MultiKernel\Console\RouteListCommand;
use Exponential\MultiKernel\Console\RouteMatchCommand;
use Exponential\MultiKernel\Console\RouteRemoveCommand;
use Exponential\MultiKernel\EventListener\MultiKernelRequestListener;
use Exponential\MultiKernel\Kernel\InstanceConfig;
use Exponential\MultiKernel\Kernel\InstanceRegistry;
use Exponential\MultiKernel\Kernel\InstanceRegistryBuilder;
use Exponential\MultiKernel\Kernel\KernelFactoryInterface;
use Exponential\MultiKernel\Proxy\ErrorPageFactory;
use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Exponential\MultiKernel\Proxy\ProxyKernelFactory;
use Exponential\MultiKernel\Routing\RouteMatcher;
use Exponential\MultiKernel\Routing\RouteTable;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

final class ExponentialMultiKernelExtension extends Extension
{
    /**
     * @var string
     */
    public const FACTORY_TAG = 'exponential_multi_kernel.kernel_factory';
    /**
     * @var string
     */
    public const ADD_STEP_TAG = 'exponential_multi_kernel.add_step_provider';
    /**
     * @var string
     */
    public const REMOVE_STEP_TAG = 'exponential_multi_kernel.remove_step_provider';
    /**
     * @var string
     */
    public const RUN_TAG = 'exponential_multi_kernel.run_provider';

    public function getAlias(): string
    {
        return 'exponential_multi_kernel';
    }

    /** @param array<array<string, mixed>> $configs */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);

        // Fail on cache warmup when the table is invalid; the message names the route (MKB-R06).
        RouteTable::fromConfig($config['routes'], array_merge(array_keys($config['instances']), ['legacy']));

        $container->setParameter('exponential_multi_kernel.line', $config['line']);
        $container->setParameter('exponential_multi_kernel.legacy', $config['legacy']);
        // Set by the legacy adapter pass when the legacy bridge is installed.
        $container->setParameter(\Exponential\MultiKernel\Legacy\LegacyAdapterPass::PARAMETER, false);
        $container->setParameter('exponential_multi_kernel.instance_names', array_keys($config['instances']));
        $container->setParameter('exponential_multi_kernel.routes', $config['routes']);
        $container->setParameter('exponential_multi_kernel.gates', array_replace(\Exponential\MultiKernel\Compatibility\CompatibilityMatrix::PASSED_GATES, $config['gates']));
        $container->setParameter('exponential_multi_kernel.extended_versions', $config['extended_versions']);
        $container->setParameter('exponential_multi_kernel.scanner.skip_non_web_files', $config['scanner']['skip_non_web_files']);

        $container->registerForAutoconfiguration(KernelFactoryInterface::class)->addTag(self::FACTORY_TAG);
        $container->registerForAutoconfiguration(\Exponential\MultiKernel\Add\AddStepProviderInterface::class)->addTag(self::ADD_STEP_TAG);
        $container->registerForAutoconfiguration(\Exponential\MultiKernel\Remove\RemoveStepProviderInterface::class)->addTag(self::REMOVE_STEP_TAG);
        $container->register(\Exponential\MultiKernel\System\ProcessComposerRunner::class);
        $container->register(\Exponential\MultiKernel\System\PdoTablePrefixChecker::class);
        $container->register(\Exponential\MultiKernel\System\PdoTableStore::class);
        $container->register(\Exponential\MultiKernel\Identity\OAuth\ClientRegistration::class)
            ->setArguments([new Reference(\Exponential\MultiKernel\System\ProcessCommandRunner::class)]);
        $container->register(\Exponential\MultiKernel\System\ProcessCommandRunner::class);
        $container->register(\Exponential\MultiKernel\System\SystemApplier::class)
            ->setArguments([new Reference(\Exponential\MultiKernel\System\ProcessCommandRunner::class)]);
        $container->setAlias(\Exponential\MultiKernel\System\TablePrefixCheckerInterface::class, \Exponential\MultiKernel\System\PdoTablePrefixChecker::class)->setPublic(true);
        $container->setAlias(\Exponential\MultiKernel\System\ComposerRunnerInterface::class, \Exponential\MultiKernel\System\ProcessComposerRunner::class)->setPublic(true);

        $container->register(RouteTable::class)
            ->setFactory([RouteTable::class, 'fromConfig'])
            ->setArguments(['%exponential_multi_kernel.routes%']);
        $container->register(RouteMatcher::class)->setArguments([new Reference(RouteTable::class)]);
        $container->register(CompatibilityChecker::class)->setArguments(['%exponential_multi_kernel.gates%', '%exponential_multi_kernel.extended_versions%']);
        $container->register(ForwardedHeaders::class)->setArguments([$config['forwarded']['mode'], $config['forwarded']['trusted_proxies']]);
        $container->register(ErrorPageFactory::class)->setArguments([
            $config['error_template'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);

        $container->register(\Exponential\MultiKernel\Hub\PlatformRoles::class)->setArguments([
            new Reference('ibexa.api.repository', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $container->register(\Exponential\MultiKernel\Identity\PlatformUserSource::class)->setArguments([
            new Reference('ibexa.api.repository', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(\Exponential\MultiKernel\Hub\PlatformRoles::class),
        ]);
        $container->register(\Exponential\MultiKernel\Identity\PlatformIdentityProvider::class)->setArguments([
            new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(\Exponential\MultiKernel\Hub\PlatformRoles::class),
            new Reference('ibexa.api.repository', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            (string) $config['firewall_context'],
        ]);
        $container->register(ProxyKernelFactory::class)
            ->setArguments([new Reference(ForwardedHeaders::class), new Reference(\Exponential\MultiKernel\Identity\PlatformIdentityProvider::class)])
            ->addTag(self::FACTORY_TAG, ['priority' => -100]);

        // One configuration service per instance: env references resolve when that instance is
        // first used, so one broken secret cannot take the other instances down.
        $configs = [];
        $types = [];
        foreach ($config['instances'] as $name => $instance) {
            $id = 'exponential_multi_kernel.instance.' . $name . '.config';
            $container->register($id, InstanceConfig::class)->setArguments([$instance]);
            $configs[$name] = new Reference($id);
            $types[$name] = $instance['kernel'];
        }
        $container->register(\Exponential\MultiKernel\Run\ProcessExecutor::class);
        $container->registerForAutoconfiguration(\Exponential\MultiKernel\Run\RunProviderInterface::class)->addTag(self::RUN_TAG);
        $container->register(InstanceRegistry::class)
            ->setFactory([InstanceRegistryBuilder::class, 'buildLazy'])
            ->setArguments([$types, ServiceLocatorTagPass::register($container, $configs), new TaggedIteratorArgument(self::FACTORY_TAG)]);

        $container->register(\Exponential\MultiKernel\EventListener\CacheTagListener::class)
            ->setArguments([
                new Reference('fos_http_cache.http.symfony_response_tagger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                $config['cache']['tag_header'],
                $config['cache']['max_tags'],
                $config['cache']['max_header_bytes'],
                new Reference(\Exponential\MultiKernel\Cache\TagUrlIndex::class),
            ])
            ->addTag('kernel.event_subscriber');

        // MKB-R23 and R24: one purge over every configured layer, and signed CloudEvents.
        $container->register(\Exponential\MultiKernel\Cache\TagUrlIndex::class)
            ->setArguments(['%kernel.project_dir%/var/multi-kernel/tag-index', $config['purge']['index_ttl']]);
        $container->register(\Exponential\MultiKernel\Cache\StreamHttpSender::class);
        $container->register(\Exponential\MultiKernel\Identity\OAuth\Discovery::class)->setArguments([new Reference(\Exponential\MultiKernel\Cache\StreamHttpSender::class)]);
        $layers = [];
        if ($config['purge']['platform']) {
            $container->register('exponential_multi_kernel.purge.platform', \Exponential\MultiKernel\Cache\PlatformPurgeLayer::class)
                ->setFactory([self::class, 'platformLayer'])
                ->setArguments([
                    new Reference('ibexa.http_cache.purge_client', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('fos_http_cache.cache_manager', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ]);
            $layers[] = new Reference('exponential_multi_kernel.purge.platform');
        }
        if ([] !== $config['purge']['varnish']['servers']) {
            $container->register('exponential_multi_kernel.purge.varnish', \Exponential\MultiKernel\Cache\VarnishPurgeLayer::class)
                ->setArguments([$config['purge']['varnish']['servers'], new Reference(\Exponential\MultiKernel\Cache\StreamHttpSender::class), $config['purge']['varnish']['method'], $config['purge']['varnish']['header']]);
            $layers[] = new Reference('exponential_multi_kernel.purge.varnish');
        }
        if (null !== $config['purge']['velocity']['panel']) {
            $container->register('exponential_multi_kernel.purge.velocity', \Exponential\MultiKernel\Cache\VelocityPurgeLayer::class)
                ->setArguments([$config['purge']['velocity']['panel'], new Reference(\Exponential\MultiKernel\Cache\StreamHttpSender::class), $config['purge']['velocity']['token'], $config['purge']['velocity']['password']]);
            $layers[] = new Reference('exponential_multi_kernel.purge.velocity');
        }
        if (null !== $config['purge']['cloudflare']['zone']) {
            $container->register('exponential_multi_kernel.purge.cloudflare', \Exponential\MultiKernel\Cache\CloudflarePurgeLayer::class)
                ->setArguments([$config['purge']['cloudflare']['zone'], (string) $config['purge']['cloudflare']['token'], new Reference(\Exponential\MultiKernel\Cache\StreamHttpSender::class), $config['purge']['cloudflare']['tag_purge'], $config['purge']['cloudflare']['api']]);
            $layers[] = new Reference('exponential_multi_kernel.purge.cloudflare');
        }
        $container->register(\Exponential\MultiKernel\Cache\PurgeDispatcher::class)
            ->setArguments([new \Symfony\Component\DependencyInjection\Argument\IteratorArgument($layers), new Reference(\Exponential\MultiKernel\Cache\TagUrlIndex::class), new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        $secrets = [];
        foreach ($config['instances'] as $instanceName => $instanceConfig) {
            $secrets[(string) $instanceName] = $instanceConfig['webhook']['secret'] ?? null;
        }
        $container->register(\Exponential\MultiKernel\Webhook\FileEventStore::class)->setArguments(['%kernel.project_dir%/var/multi-kernel/events']);
        $container->register(\Exponential\MultiKernel\Webhook\CloudEventVerifier::class)
            ->setArguments([new Reference(\Exponential\MultiKernel\Webhook\FileEventStore::class), $config['webhooks']['max_age']]);
        $accept = $config['accept_identity'];
        if ($accept['enabled']) {
            // An env reference (json:...) resolves when the service is built, so it is passed as is.
            $acceptKeys = $accept['keys'];
            $container->register('exponential_multi_kernel.accept_identity.keys', \Exponential\MultiKernel\Identity\KeyRing::class)
                ->setFactory([\Exponential\MultiKernel\Identity\KeyRing::class, 'fromBase64'])->setArguments([$acceptKeys]);
            $container->register('exponential_multi_kernel.accept_identity.verifier', \Exponential\MultiKernel\Identity\AssertionVerifier::class)
                ->setArguments([new Reference('exponential_multi_kernel.accept_identity.keys'), (string) $accept['audience'], new Reference(\Exponential\MultiKernel\Identity\InMemoryNonceStore::class)]);
            $container->register(\Exponential\MultiKernel\Identity\InMemoryNonceStore::class);
            $container->register(\Exponential\MultiKernel\Identity\AssertionLoginListener::class)
                ->setArguments([
                    new Reference('exponential_multi_kernel.accept_identity.verifier'),
                    new Reference('ibexa.api.repository', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference((string) $accept['user_provider'], ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    (string) ($accept['firewall_context'] ?? $config['firewall_context']),
                ])
                ->addTag('kernel.event_subscriber');
        }
        // MKB-R05: the profiler panel; the tag counts only where the profiler is enabled.
        $container->register(\Exponential\MultiKernel\DataCollector\MultiKernelDataCollector::class)
            ->addTag('data_collector', ['template' => '@ExponentialMultiKernel/Collector/multi_kernel.html.twig', 'id' => 'exp_mkb', 'priority' => 150]);
        $hub = $config['hub'];
        $container->register(\Exponential\MultiKernel\Hub\SummaryStore::class)->setArguments([$hub['database_url']]);
        if ($hub['enabled']) {
            $container->register(\Exponential\MultiKernel\Hub\Visibility::class)->setArguments([$hub['visibility']]);
            $container->register(\Exponential\MultiKernel\Hub\MenuProvider::class)->setArguments([array_values((array) $hub['menu'])]);
            if (!$container->has(\Exponential\MultiKernel\Hub\PlatformSearchInterface::class)) {
                $container->register(\Exponential\MultiKernel\Hub\PlatformSearchInterface::class, \Exponential\MultiKernel\Hub\PlatformContentSearch::class)->setArguments([
                    new Reference('ibexa.api.repository', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ]);
            }
            $container->register(\Exponential\MultiKernel\Hub\HubListener::class)
                ->setArguments([
                    new Reference(\Exponential\MultiKernel\Hub\SummaryStore::class),
                    new Reference(\Exponential\MultiKernel\Hub\Visibility::class),
                    new Reference(\Exponential\MultiKernel\Hub\MenuProvider::class),
                    new Reference(\Exponential\MultiKernel\Hub\PlatformSearchInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                    new Reference(\Exponential\MultiKernel\Hub\PlatformRoles::class),
                ])
                ->setPublic(true)
                ->addTag('controller.service_arguments');
        }
        $container->register(\Exponential\MultiKernel\Webhook\WebhookListener::class)
            ->setArguments([new Reference(\Exponential\MultiKernel\Webhook\CloudEventVerifier::class), new Reference(\Exponential\MultiKernel\Cache\PurgeDispatcher::class), $secrets, $config['webhooks']['path'], $hub['enabled'] ? new Reference(\Exponential\MultiKernel\Hub\SummaryStore::class) : null])
            ->addTag('kernel.event_subscriber');

        $container->register(MultiKernelRequestListener::class)
            ->setArguments([
                new Reference(RouteMatcher::class),
                new Reference(InstanceRegistry::class),
                new Reference(ErrorPageFactory::class),
                new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                $config['routing']['platform_routes_first'],
                $config['routing']['catch_all_routes'],
                $config['routing']['fallback'],
            ])
            ->addTag('kernel.event_subscriber');

        $container->register(ConfigFile::class)->setArguments(['%kernel.project_dir%/' . ConfigFile::FILE_2X]);
        $container->register(PlanWriter::class)->setArguments(['%kernel.project_dir%/var/multi-kernel/plans']);

        $commands = [
            RouteListCommand::class => [new Reference(ConfigFile::class), '%' . \Exponential\MultiKernel\Legacy\LegacyAdapterPass::PARAMETER . '%'],
            RouteMatchCommand::class => [new Reference(ConfigFile::class)],
            RouteAddCommand::class => [new Reference(ConfigFile::class), new Reference(PlanWriter::class)],
            RouteRemoveCommand::class => [new Reference(ConfigFile::class), new Reference(PlanWriter::class)],
            RouteExportCommand::class => [new Reference(ConfigFile::class), new Reference(PlanWriter::class)],
            \Exponential\MultiKernel\Console\KernelStatusCommand::class => [new Reference(ConfigFile::class)],
            \Exponential\MultiKernel\Console\SyncUsersCommand::class => [new Reference(ConfigFile::class), new Reference(\Exponential\MultiKernel\Identity\PlatformUserSource::class, ContainerInterface::NULL_ON_INVALID_REFERENCE), '%kernel.project_dir%'],
            KernelListCommand::class => [new Reference(ConfigFile::class), '%' . \Exponential\MultiKernel\Legacy\LegacyAdapterPass::PARAMETER . '%'],
            KernelAddCommand::class => [
                new Reference(ConfigFile::class),
                new Reference(PlanWriter::class),
                new Reference(CompatibilityChecker::class),
                '%exponential_multi_kernel.line%',
                'mysql',
                new TaggedIteratorArgument(self::ADD_STEP_TAG),
                '%kernel.project_dir%',
                new Reference(\Exponential\MultiKernel\System\SystemApplier::class),
                new Reference(\Exponential\MultiKernel\Identity\OAuth\ClientRegistration::class),
            ],
            \Exponential\MultiKernel\Console\KernelRunCommand::class => [
                new Reference(ConfigFile::class),
                ServiceLocatorTagPass::register($container, $configs),
                new TaggedIteratorArgument(self::RUN_TAG),
                new Reference(\Exponential\MultiKernel\Run\ProcessExecutor::class),
                '%kernel.project_dir%',
            ],
            \Exponential\MultiKernel\Console\KernelConformanceCommand::class => [new Reference(ConfigFile::class), new Reference(InstanceRegistry::class), '%kernel.project_dir%'],
            \Exponential\MultiKernel\Console\SystemApplyCommand::class => [new Reference(ConfigFile::class), new Reference(PlanWriter::class), new Reference(\Exponential\MultiKernel\System\SystemApplier::class), '%kernel.project_dir%'],
            \Exponential\MultiKernel\Console\KernelRemoveCommand::class => [
                new Reference(ConfigFile::class),
                new Reference(PlanWriter::class),
                '%kernel.project_dir%',
                new Reference(\Exponential\MultiKernel\System\PdoTableStore::class),
                new Reference(\Exponential\MultiKernel\System\SystemApplier::class),
                null,
                new TaggedIteratorArgument(self::REMOVE_STEP_TAG),
            ],
            \Exponential\MultiKernel\Console\AdvisoriesRefreshCommand::class => ['%kernel.project_dir%'],
            \Exponential\MultiKernel\Console\CachePurgeCommand::class => [new Reference(\Exponential\MultiKernel\Cache\PurgeDispatcher::class)],
            \Exponential\MultiKernel\Console\HubCommand::class => [new Reference(\Exponential\MultiKernel\Hub\SummaryStore::class)],
            KernelDoctorCommand::class => [new Reference(ConfigFile::class), new Reference(CompatibilityChecker::class), '%exponential_multi_kernel.line%', '%kernel.project_dir%', new Reference(\Exponential\MultiKernel\Identity\OAuth\Discovery::class)],
        ];
        foreach ($commands as $class => $arguments) {
            $container->setDefinition($class, (new Definition($class, $arguments))->addTag('console.command'));
        }
    }

    /**
     * The platform layer over whichever purge client the platform has; a no-op layer when none.
     *
     * @param object|null $purgeClient  Ibexa\Contracts\HttpCache\PurgeClient\PurgeClientInterface
     * @param object|null $cacheManager FOS\HttpCacheBundle\CacheManager
     */
    public static function platformLayer($purgeClient, $cacheManager): \Exponential\MultiKernel\Cache\PlatformPurgeLayer
    {
        return new \Exponential\MultiKernel\Cache\PlatformPurgeLayer($purgeClient ?? $cacheManager ?? new class {
            /** @param list<string> $tags */
            public function purge(array $tags): void
            {
            }
        });
    }
}
