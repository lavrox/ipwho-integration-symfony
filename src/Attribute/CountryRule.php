<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Attribute;

use Ipwho\Symfony\Countries;

/** A country rule for a controller class or method. Use BlockCountries or AllowCountries. */
abstract class CountryRule
{
    /** @var list<string> */
    public readonly array $countries;

    /**
     * @param  array<string>|string  $countries  Two-letter codes.
     * @param  'allow'|'block'|null  $unknown  What to do when the country is unknown. Default: "ipwho.unknown_country".
     * @param  int|null  $status  The status of a refusal. Default: "ipwho.refusal_status".
     */
    public function __construct(
        array|string $countries,
        public readonly ?string $unknown = null,
        public readonly ?int $status = null,
    ) {
        $name = '#['.substr((string) strrchr(static::class, '\\'), 1).']';
        $this->countries = Countries::codes((array) $countries, $name);

        if ($unknown !== null) {
            Countries::unknown($unknown, $name);
        }

        if ($status !== null) {
            Countries::status($status, $name);
        }
    }

    public function refuses(?string $country, string $defaultUnknown): bool
    {
        return $country === null
            ? ($this->unknown ?? $defaultUnknown) === 'block'
            : $this->refusesCountry(strtoupper($country));
    }

    abstract protected function refusesCountry(string $code): bool;
}
