<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use InvalidArgumentException;

/** Checks the settings of a country rule. */
final class Countries
{
    /**
     * @param  array<mixed>  $codes
     * @return list<string> Upper case, without blanks or repeats.
     */
    public static function codes(array $codes, string $rule): array
    {
        $set = [];

        foreach ($codes as $value) {
            if (! is_string($value)) {
                throw new InvalidArgumentException("{$rule}: a country code must be a string");
            }

            $code = strtoupper(trim($value));

            if ($code === '') {
                continue;
            }

            if ($code === 'UK') {
                throw new InvalidArgumentException("{$rule}: use \"GB\" for the United Kingdom");
            }

            if ($code === 'EU') {
                throw new InvalidArgumentException("{$rule}: \"EU\" is not a country. List each one, or check isEU");
            }

            if (preg_match('/^[A-Z]{2}$/D', $code) !== 1) {
                throw new InvalidArgumentException("{$rule}: \"{$value}\" is not a two-letter country code");
            }

            $set[$code] = $code;
        }

        return array_values($set);
    }

    public static function unknown(mixed $value, string $rule): string
    {
        if ($value !== 'allow' && $value !== 'block') {
            throw new InvalidArgumentException("{$rule}: unknown must be \"allow\" or \"block\"");
        }

        return $value;
    }

    public static function status(mixed $value, string $rule): int
    {
        if (! is_int($value) || $value < 400 || $value > 599) {
            throw new InvalidArgumentException("{$rule}: status must be a whole number from 400 to 599");
        }

        return $value;
    }
}
