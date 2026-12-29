<?php

// A whole Symfony app in one file. From the repository root:
//
//   composer install
//   IPWHO_API_KEY=your-key php -S 127.0.0.1:8000 example/index.php
//
// From your own machine the address is private, so no lookup is made and the
// answer is {"error":"no_public_ip"}. To try a visitor's address, trust your own
// machine as a proxy (while testing only):
//
//   TRUSTED_PROXIES=127.0.0.1 IPWHO_API_KEY=your-key php -S 127.0.0.1:8000 example/index.php
//   curl -H 'X-Forwarded-For: 91.0.0.1' http://127.0.0.1:8000/

use Ipwho\Symfony\Attribute\AllowCountries;
use Ipwho\Symfony\Attribute\BlockCountries;
use Ipwho\Symfony\IpInfo;
use Ipwho\Symfony\IpwhoSymfonyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Attribute\Route;

require __DIR__.'/../vendor/autoload.php';

final class ExampleKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new IpwhoSymfonyBundle()];
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $framework = ['secret' => 'example', 'lock' => 'flock'];

        if ($proxies = getenv('TRUSTED_PROXIES')) {
            $framework += ['trusted_proxies' => $proxies, 'trusted_headers' => ['x-forwarded-for', 'x-forwarded-port', 'x-forwarded-proto']];
        }

        $container->extension('framework', $framework);
    }

    #[Route('/')]
    public function home(IpInfo $visitor): JsonResponse
    {
        return new JsonResponse([
            'countryCode' => $visitor->countryCode,
            'currency' => $visitor->currency,
            'timezone' => $visitor->timezone,
            'isVpn' => $visitor->isVpn,
            'isTor' => $visitor->isTor,
            'error' => $visitor->error,
        ]);
    }

    // Refused for the listed countries.
    #[Route('/shop')]
    #[BlockCountries(['AQ'])]
    public function shop(IpInfo $visitor): Response
    {
        return new Response('Shop open. Prices in '.($visitor->currency ?? 'USD').".\n");
    }

    // Only for Australia and New Zealand, and refused when the country is unknown.
    #[Route('/anz')]
    #[AllowCountries(['AU', 'NZ'], unknown: 'block')]
    public function anz(): Response
    {
        return new Response("Kia ora, and g'day.\n");
    }
}

$kernel = new ExampleKernel('dev', false);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
