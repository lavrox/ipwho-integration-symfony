<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Ipwho\Symfony\Attribute\AllowCountries;

#[AllowCountries(['AU'])]
abstract class MembersOnly
{
}
