<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Attribute;

use Attribute;

/** Refuses visitors from the listed countries. */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final class BlockCountries extends CountryRule
{
    protected function refusesCountry(array $codes, string $code): bool
    {
        return in_array($code, $codes, true);
    }
}
