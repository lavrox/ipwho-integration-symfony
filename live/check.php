<?php

// One real lookup through the bundle, in a one-file Symfony app like example/index.php.

declare(strict_types=1);

use Ipwho\Symfony\IpInfo;
use Ipwho\Symfony\IpwhoSymfonyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Attribute\Route;

require __DIR__.'/../vendor/autoload.php';

final class LiveKernel extends Kernel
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
        $container->extension('framework', ['secret' => 'live', 'lock' => 'flock']);
        // More time than a web request gets.
        $container->extension('ipwho', ['timeout' => 10.0]);
    }

    #[Route('/')]
    public function home(IpInfo $visitor): JsonResponse
    {
        return new JsonResponse([
            'countryCode' => $visitor->countryCode,
            'currency' => $visitor->currency,
            'timezone' => $visitor->timezone,
            'error' => $visitor->error,
        ]);
    }
}

if (trim((string) getenv('IPWHO_API_KEY')) === '') {
    echo "LIVE FAIL IPWHO_API_KEY is empty\n";
    exit(1);
}

try {
    $kernel = new LiveKernel('dev', false);
    $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '91.0.0.1']);
    // false: an exception comes here instead of being logged by Symfony.
    $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    $info = json_decode((string) $response->getContent(), true);

    if ($response->getStatusCode() !== 200
        || ! is_array($info)
        || $info['error'] !== null
        || preg_match('/^[A-Z]{2}$/D', (string) $info['countryCode']) !== 1
        || $info['currency'] === null
        || $info['timezone'] === null) {
        echo 'LIVE FAIL error='.($info['error'] ?? 'incomplete_answer')."\n";
        exit(1);
    }

    echo "LIVE OK country={$info['countryCode']} currency={$info['currency']} timezone={$info['timezone']}\n";
} catch (Throwable $error) {
    echo 'LIVE FAIL '.get_class($error)."\n";
    exit(1);
}
