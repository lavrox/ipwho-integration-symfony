<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Ipwho\Symfony\IpResolverInterface;
use Symfony\Component\HttpFoundation\Request;

final class FixedIp implements IpResolverInterface
{
    public function getIp(Request $request): ?string
    {
        return '91.0.0.9';
    }
}
