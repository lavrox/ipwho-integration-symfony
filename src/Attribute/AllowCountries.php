<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Attribute;

use Attribute;
use InvalidArgumentException;

/** Lets through only visitors from the listed countries (see $unknown). */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final class AllowCountries extends CountryRule
{
    public function __construct(array|string $countries, ?string $unknown = null, ?int $status = null)
    {
        parent::__construct($countries, $unknown, $status);

        if ($this->countries === []) {
            throw new InvalidArgumentException('#[AllowCountries]: the list is empty, which would block every country');
        }
    }

    protected function refusesCountry(string $code): bool
    {
        return ! in_array($code, $this->countries, true);
    }
}
