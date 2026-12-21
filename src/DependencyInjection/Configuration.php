<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\DependencyInjection;

use Exponential\MultiKernel\Proxy\Header\ForwardedHeaders;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * The schema of app/config/exponential_multi_kernel.yml (2.5; config/packages/exponential_multi_kernel.yaml on 3.3 and newer) (MKB-R06). An invalid file refuses
 * to load on cache warmup, and the error names the offending path (for example
 * "exponential_multi_kernel.routes.blog.routing").
 */
final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        // Symfony 3.4: the root is named by root(), not by the constructor.
        $tree = new TreeBuilder();
        /** @var \Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition $root */
        $root = $tree->root('exponential_multi_kernel');

        $root
            ->children()
                ->scalarNode('line')->defaultValue('2.5')->info('The platform line this install runs (2.5, 3.3, 4.6, 5.x, 6.x).')->end()
                ->arrayNode('gates')
                    ->info('WP0 gate results: true passed, false failed; a missing gate is not proven yet.')
                    ->useAttributeAsKey('name')
                    ->booleanPrototype()->end()
                ->end()
                ->arrayNode('extended_versions')
                    ->info('Prepared kernel versions released after decision 11 ("wordpress:7", "drupal:12"). Off until the owner widens decision 11.')
                    ->scalarPrototype()
                        ->validate()
                            ->ifNotInArray(\Exponential\MultiKernel\Compatibility\CompatibilityMatrix::pending())
                            ->thenInvalid('%s is not a prepared kernel version.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('forwarded')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('mode')->values([ForwardedHeaders::MODE_STRIP_SET, ForwardedHeaders::MODE_APPEND, ForwardedHeaders::MODE_RFC7239])->defaultValue(ForwardedHeaders::MODE_STRIP_SET)->end()
                        ->arrayNode('trusted_proxies')->scalarPrototype()->end()->end()
                    ->end()
                ->end()
                ->arrayNode('cache')
                    ->info('Upstream cache tags merged into the platform\'s HTTP cache tags (MKB-R22).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('tag_header')->defaultValue('xkey')->info('Header written when FOSHttpCache\'s response tagger is not installed.')->end()
                        ->integerNode('max_tags')->defaultValue(100)->min(1)->end()
                        ->integerNode('max_header_bytes')->defaultValue(4096)->min(64)->end()
                    ->end()
                ->end()
                ->arrayNode('routing')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('platform_routes_first')->defaultTrue()->end()
                        ->arrayNode('catch_all_routes')
                            ->info('Platform routes that only catch what nothing else wants (the legacy fallback); they do not hide a multi-kernel route.')
                            ->scalarPrototype()->end()
                            ->defaultValue(['_ezpublishLegacyRoute', 'ez_legacy', 'ibexa.legacy', 'exponential.legacy'])
                        ->end()
                        ->arrayNode('fallback')
                            ->info('Ordered fallback chain: instances tried, by matches(), when the platform answers 404.')
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
                ->booleanNode('legacy')->defaultTrue()->info('Register Exponential legacy as the instance "legacy" when the legacy bridge is installed (decision 15).')->end()
                ->scalarNode('error_template')->defaultNull()->end()
                ->arrayNode('scanner')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('skip_non_web_files')
                            ->defaultTrue()
                            ->info('Skip files that never load in a web request (Scanner\\NonWebFiles) when scanning for collisions.')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('instances')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('kernel')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('version')->defaultValue('*')->end()
                            ->enumNode('mode')->values(['in-process', 'proxy'])->isRequired()->end()
                            ->scalarNode('mode_reason')->defaultNull()->end()
                            ->scalarNode('root')->defaultNull()->info('The foreign kernel root (in-process) or document root (proxy).')->end()
                            ->scalarNode('public_base_url')->defaultNull()->end()
                            ->arrayNode('upstream_base_urls')->scalarPrototype()->end()->end()
                            ->booleanNode('prefix_cookies')->defaultFalse()->end()
                            ->arrayNode('transport')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->enumNode('type')->values(['fastcgi', 'http'])->defaultValue('fastcgi')->end()
                                    ->scalarNode('address')->defaultNull()->info('unix:///run/php-fpm/<pool>.sock, tcp://host:port or http://host:port')->end()
                                    ->scalarNode('script_filename')->defaultNull()->end()
                                    ->scalarNode('script_name')->defaultValue('/index.php')->end()
                                    ->arrayNode('scripts')
                                        ->info('More front controllers by path prefix, e.g. Joomla: { /administrator: administrator/index.php, /api: api/index.php }')
                                        ->useAttributeAsKey('prefix')
                                        ->normalizeKeys(false)
                                        ->scalarPrototype()->end()
                                    ->end()
                                    ->integerNode('connect_timeout_ms')->defaultValue(1000)->min(1)->end()
                                    ->integerNode('read_timeout_ms')->defaultValue(15000)->min(1)->end()
                                    ->scalarNode('breaker')->defaultValue('5/30/60')->end()
                                    ->variableNode('tls')->defaultValue([])->info('HTTP transport, mTLS: cafile, local_cert, local_pk, peer_name (file paths, never key material).')->end()
                                ->end()
                            ->end()
                            ->arrayNode('identity')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->enumNode('mode')->values(['assertion', 'oauth', 'none'])->defaultValue('assertion')->end()
                                    ->variableNode('keys')->defaultValue([])->info('key id => base64 secret, current first; use an env or expSecrets reference, never a literal.')->end()
                                    ->integerNode('ttl')->defaultValue(30)->min(1)->max(30)->end()
                                    ->scalarNode('client_id')->defaultNull()->info('oauth: the public client registered in Exponential (MKB-R16).')->end()
                                    ->scalarNode('issuer')->defaultNull()->info('oauth: the Exponential OAuth issuer URL.')->end()
                                    ->arrayNode('redirect_uris')->scalarPrototype()->end()->end()
                                ->end()
                            ->end()
                            ->variableNode('options')->defaultValue([])->info('Bridge-specific settings.')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('routes')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('upstream')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('path')->defaultNull()->end()
                            ->scalarNode('path_pattern')->defaultNull()->end()
                            ->scalarNode('host')->defaultNull()->end()
                            ->arrayNode('methods')->scalarPrototype()->end()->end()
                            ->arrayNode('siteaccess')->scalarPrototype()->end()->end()
                            ->integerNode('priority')->defaultValue(0)->end()
                            ->enumNode('routing')->values(['bundle', 'edge'])->defaultValue('bundle')->end()
                            ->booleanNode('strip_prefix')->defaultFalse()->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $tree;
    }
}
