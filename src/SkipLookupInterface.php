<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use Symfony\Component\HttpFoundation\Request;

/** Which requests make no lookup. Set "ipwho.skip" to your service. */
interface SkipLookupInterface
{
    public function skip(Request $request): bool;
}
