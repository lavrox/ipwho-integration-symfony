<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Attribute;

use Attribute;
use InvalidArgumentException;

/** Lets through only visitors from the listed countries (see $unknown). */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final class AllowCountries extends CountryRule
{
    public function codes(): array
    {
        $codes = parent::codes();

        if ($codes === []) {
            throw new InvalidArgumentException('#[AllowCountries]: the list is empty, which would block every country');
        }

        return $codes;
    }

    protected function refusesCountry(array $codes, string $code): bool
    {
        return ! in_array($code, $codes, true);
    }
}
