<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use InvalidArgumentException;
use Ipwho\Symfony\ArgumentResolver\IpInfoValueResolver;
use Ipwho\Symfony\EventListener\IpwhoSubscriber;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/** The name is the one Symfony Flex looks for, so it registers the bundle itself. */
final class IpwhoSymfonyBundle extends AbstractBundle
{
    protected string $extensionAlias = 'ipwho';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('api_key')->defaultValue('%env(default::IPWHO_API_KEY)%')
                    ->info('Sent in the X-API-Key header. Free key: https://www.ipwho.org/free-plan')->end()
                ->floatNode('timeout')->defaultValue(1.5)->min(0.001)->max(60)
                    ->info('Time limit for a lookup, in seconds. A stuck DNS resolver can go past it.')->end()
                ->integerNode('cache_ttl')->defaultValue(86400)->min(0)
                    ->info('How long an answer is kept, in seconds.')->end()
                ->integerNode('max_entries')->defaultValue(10000)->min(1)
                    ->info('Most addresses kept in the cache.')->end()
                ->scalarNode('cache')->defaultValue('cache.app')->cannotBeEmpty()
                    ->info('A PSR-6 cache pool that is shared between requests.')->end()
                ->scalarNode('http_client')->defaultNull()
                    ->info('An HttpClientInterface service. Default: a client of its own.')->end()
                ->scalarNode('ip_resolver')->defaultNull()
                    ->info('A service implementing IpResolverInterface.')->end()
                ->scalarNode('skip')->defaultNull()
                    ->info('A service implementing SkipLookupInterface.')->end()
                ->variableNode('block_countries')->defaultValue([])
                    ->info('Refused across the whole app.')->end()
                ->variableNode('allow_countries')->defaultNull()
                    ->info('If set, only these are let into the app.')->end()
                ->enumNode('unknown_country')->values(['allow', 'block'])->defaultValue('allow')->end()
                ->integerNode('refusal_status')->defaultValue(403)->min(400)->max(599)->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $block = $this->countries($config['block_countries'], 'ipwho.block_countries');
        $allow = null;

        if ($config['allow_countries'] !== null) {
            $allow = $this->countries($config['allow_countries'], 'ipwho.allow_countries');

            if ($allow === []) {
                throw new InvalidArgumentException('ipwho.allow_countries: the list is empty, which would block every country');
            }
        }

        $services = $container->services();

        $services->set('ipwho.reporter', Reporter::class)
            ->args([service('logger')->nullOnInvalid(), service('event_dispatcher')->nullOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'ipwho']);

        $services->set('ipwho.store', CacheStore::class)
            ->args([service($config['cache']), service('lock.factory')->nullOnInvalid(), service('ipwho.reporter')]);

        // Its own client by default, so the profiler never records the key.
        $http = $config['http_client'];

        if ($http === null) {
            $http = 'ipwho.http_client';
            $services->set($http, HttpClientInterface::class)->factory([HttpClient::class, 'create']);
        }

        $services->set('ipwho.client', LookupClient::class)
            ->factory([LookupClient::class, 'create'])
            ->args([
                $config['api_key'],
                service($http),
                service('ipwho.store'),
                $config['timeout'],
                $config['cache_ttl'],
                $config['max_entries'],
                service('ipwho.reporter'),
            ]);

        $services->set(Visitor::class)
            ->args([
                // Built on the first lookup, so a build step needs no key.
                service_closure('ipwho.client'),
                service('request_stack'),
                $config['ip_resolver'] === null ? null : service($config['ip_resolver']),
                $config['skip'] === null ? null : service($config['skip']),
            ]);

        $services->set('ipwho.subscriber', IpwhoSubscriber::class)
            ->args([
                service(Visitor::class),
                service('event_dispatcher'),
                $block,
                $allow,
                $config['unknown_country'],
                $config['refusal_status'],
            ])
            ->tag('kernel.event_subscriber');

        $services->set('ipwho.argument_resolver', IpInfoValueResolver::class)
            ->args([service(Visitor::class)])
            ->tag('controller.argument_value_resolver', ['priority' => 150]);
    }

    /** @return list<string> */
    private function countries(mixed $codes, string $name): array
    {
        if (! is_array($codes)) {
            throw new InvalidArgumentException("{$name}: pass a list of two-letter country codes");
        }

        return Countries::codes($codes, $name);
    }
}
