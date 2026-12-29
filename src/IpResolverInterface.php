<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use Symfony\Component\HttpFoundation\Request;

/** Where the visitor's address comes from, when it isn't Request::getClientIp(). Set "ipwho.ip_resolver" to your service. */
interface IpResolverInterface
{
    public function getIp(Request $request): ?string;
}
