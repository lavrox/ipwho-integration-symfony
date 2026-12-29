<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use JsonSerializable;

/** What is known about one visitor. Any value can be null. */
final class IpInfo implements JsonSerializable
{
    public readonly ?string $countryCode;

    public readonly ?string $country;

    public readonly ?bool $isEU;

    public readonly ?string $currency;

    public readonly ?string $timezone;

    public readonly ?bool $isVpn;

    public readonly ?bool $isTor;

    /**
     * @param  array<string, mixed>|null  $data  The API's `data`, with its own key names.
     * @param  string|null  $error  Why there is no answer, or null when answered.
     */
    public function __construct(
        public readonly ?string $ip = null,
        public readonly ?array $data = null,
        public readonly ?string $error = null,
    ) {
        $geo = $data['geoLocation'] ?? null;

        $this->countryCode = self::text($geo['countryCode'] ?? null);
        $this->country = self::text($geo['country'] ?? null);
        // With no country the API can still say is_in_eu: true, so it is not trusted.
        $this->isEU = $this->countryCode === null ? null : self::flag($geo['is_in_eu'] ?? null);
        $this->currency = self::text($data['currency']['code'] ?? null);
        $this->timezone = self::text($data['timezone']['time_zone'] ?? null);
        $this->isVpn = self::flag($data['security']['isVpn'] ?? null);
        $this->isTor = self::flag($data['security']['isTor'] ?? null);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'ip' => $this->ip,
            'countryCode' => $this->countryCode,
            'country' => $this->country,
            'isEU' => $this->isEU,
            'currency' => $this->currency,
            'timezone' => $this->timezone,
            'isVpn' => $this->isVpn,
            'isTor' => $this->isTor,
            'data' => $this->data,
            'error' => $this->error,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function flag(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }
}
