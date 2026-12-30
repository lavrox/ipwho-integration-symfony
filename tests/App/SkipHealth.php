<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Ipwho\Symfony\SkipLookupInterface;
use Symfony\Component\HttpFoundation\Request;

final class SkipHealth implements SkipLookupInterface
{
    public function skip(Request $request): bool
    {
        return $request->getPathInfo() === '/health';
    }
}
