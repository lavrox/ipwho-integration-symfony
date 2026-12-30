<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Ipwho\Symfony\Attribute\BlockCountries;
use Symfony\Component\HttpFoundation\Response;

#[BlockCountries(['DE'])]
class Shop
{
    public function __invoke(): Response
    {
        return new Response('ok');
    }
}
