<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Ipwho\Symfony\Event\CountryRefusedEvent;
use Ipwho\Symfony\Event\LookupFailedEvent;
use Ipwho\Symfony\IpwhoSymfonyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** A real Symfony app in a directory of its own, with a stand-in for the API. */
class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /** @param array<string, mixed> $ipwho The bundle's config. */
    public function __construct(private readonly array $ipwho, private readonly string $dir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new IpwhoSymfonyBundle()];
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function getCacheDir(): string
    {
        return $this->dir.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->dir.'/log';
    }

    /** One compiled class per app, as tests boot apps with different config. */
    protected function getContainerClass(): string
    {
        return parent::getContainerClass().md5($this->dir);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'lock' => 'flock',
            'trusted_proxies' => '127.0.0.1',
            'trusted_headers' => ['x-forwarded-for'],
        ]);
        $container->extension('ipwho', $this->ipwho);

        $services = $container->services();
        $services->set('logger', TestLogger::class)->public();
        $services->set('test.api', HttpClientInterface::class)->factory([FakeApi::class, 'create']);
        $services->set('test.local', HttpClientInterface::class)->factory([LocalHttpClient::class, 'create']);
        $services->set('test.broken_pool', BrokenPool::class);
        $services->set(FixedIp::class);
        $services->set(SkipHealth::class);
        $services->set(Pages::class)->autowire()->autoconfigure()->public()->tag('controller.service_arguments');
        $services->set(Shop::class)->public()->tag('controller.service_arguments');
        $services->set(Account::class)->public()->tag('controller.service_arguments');
        $services->set(TestListener::class)
            ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'request', 'priority' => 8])
            ->tag('kernel.event_listener', ['event' => LookupFailedEvent::class, 'method' => 'failed'])
            ->tag('kernel.event_listener', ['event' => CountryRefusedEvent::class, 'method' => 'refused']);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $pages = [
            'home' => '/', 'health' => '/health', 'blocked' => '/blocked', 'legal' => '/legal',
            'other' => '/other', 'eu' => '/eu', 'au' => '/au', 'lenient' => '/lenient', 'strict' => '/strict',
            'forwarding' => '/forwarding', 'badCode' => '/bad-code',
        ];

        foreach ($pages as $method => $path) {
            $routes->add($method, $path)->controller([Pages::class, $method]);
        }

        $routes->add('formats', '/report.{_format}')->controller([Pages::class, 'blocked'])->defaults(['_format' => 'html']);
        $routes->add('shop', '/shop')->controller(Shop::class);
        $routes->add('account', '/account')->controller([Account::class, 'show']);
    }
}
