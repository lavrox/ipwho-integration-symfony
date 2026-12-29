<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Symfony\Component\HttpFoundation\Response;

/** Its rule is on the parent class. */
class Account extends MembersOnly
{
    public function show(): Response
    {
        return new Response('ok');
    }
}
