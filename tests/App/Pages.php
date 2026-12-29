<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Ipwho\Symfony\Attribute\AllowCountries;
use Ipwho\Symfony\Attribute\BlockCountries;
use Ipwho\Symfony\IpInfo;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class Pages
{
    public function home(IpInfo $visitor): JsonResponse
    {
        return new JsonResponse($visitor);
    }

    public function health(Request $request): JsonResponse
    {
        return new JsonResponse($request->attributes->get('_ipwho'));
    }

    #[BlockCountries(['de'])]
    public function blocked(): Response
    {
        return new Response('ok');
    }

    #[BlockCountries('DE', status: 451)]
    public function legal(): Response
    {
        return new Response('ok');
    }

    #[BlockCountries(['FR'])]
    public function other(): Response
    {
        return new Response('ok');
    }

    #[AllowCountries(['DE', 'FR'])]
    public function eu(): Response
    {
        return new Response('ok');
    }

    #[AllowCountries(['AU'])]
    public function au(): Response
    {
        return new Response('ok');
    }

    #[AllowCountries(['AU'])]
    #[BlockCountries(['DE'])]
    public function lenient(): Response
    {
        return new Response('ok');
    }

    #[BlockCountries(['DE'], unknown: 'block')]
    public function strict(): Response
    {
        return new Response('ok');
    }

    /** Hands over to a guarded action with a sub-request, as forward() does. */
    public function forwarding(Request $request, HttpKernelInterface $kernel): Response
    {
        $sub = $request->duplicate(attributes: ['_controller' => self::class.'::blocked']);

        return $kernel->handle($sub, HttpKernelInterface::SUB_REQUEST);
    }

    #[BlockCountries(['UK'])]
    public function badCode(): Response
    {
        return new Response('ok');
    }
}
