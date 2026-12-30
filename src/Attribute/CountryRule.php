<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Attribute;

use InvalidArgumentException;
use Ipwho\Symfony\Countries;

/**
 * A country rule for a controller class or method. Use BlockCountries or AllowCountries.
 *
 * The settings are checked when the rule is applied, not in the constructor:
 * Symfony also builds attributes itself, including while it handles an error.
 */
abstract class CountryRule
{
    /**
     * @param  array<string>|string  $countries  Two-letter codes.
     * @param  'allow'|'block'|null  $unknown  What to do when the country is unknown. Default: "ipwho.unknown_country".
     * @param  int|null  $status  The status of a refusal. Default: "ipwho.refusal_status".
     */
    public function __construct(
        public readonly array|string $countries,
        public readonly ?string $unknown = null,
        public readonly ?int $status = null,
    ) {}

    /**
     * The rule's codes, in upper case.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException when the rule has a mistake in it.
     */
    public function codes(): array
    {
        $name = '#['.substr((string) strrchr(static::class, '\\'), 1).']';
        $codes = Countries::codes((array) $this->countries, $name);

        if ($this->unknown !== null) {
            Countries::unknown($this->unknown, $name);
        }

        if ($this->status !== null) {
            Countries::status($this->status, $name);
        }

        return $codes;
    }

    public function refuses(?string $country, string $defaultUnknown): bool
    {
        $codes = $this->codes(); // a mistake is an error even when the country is unknown

        return $country === null
            ? ($this->unknown ?? $defaultUnknown) === 'block'
            : $this->refusesCountry($codes, strtoupper($country));
    }

    /** @param list<string> $codes */
    abstract protected function refusesCountry(array $codes, string $code): bool;
}
