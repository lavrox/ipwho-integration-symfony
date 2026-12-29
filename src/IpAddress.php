<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

/** Cleans up visitor addresses, and keeps private and reserved ones from being sent. */
final class IpAddress
{
    // These have no location, and asking about them still uses a lookup.
    private const NOT_PUBLIC = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
        ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.168.0.0', 16],
        ['192.0.0.0', 24], ['192.0.2.0', 24], ['198.18.0.0', 15], ['198.51.100.0', 24],
        ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ['::', 128], ['::1', 128], ['64:ff9b::', 96], ['2001:db8::', 32],
        ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
    ];

    /** A public IP address in plain form, or null. */
    public static function publicAddress(?string $value): ?string
    {
        $ip = trim((string) $value);
        // Some load balancers add a port: 203.0.113.7:5555 or [2001:db8::1]:5555.
        $ip = (string) preg_replace(['/^\[(.*)\](:\d+)?$/', '/^([\d.]+):\d+$/'], '$1', $ip);
        $ip = explode('%', $ip, 2)[0]; // zone ID

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $bytes = (string) inet_pton($ip);

        // An IPv4 address written as IPv6, in any spelling, is looked up as IPv4.
        if (strlen($bytes) === 16 && str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            $bytes = substr($bytes, 12);
            $ip = (string) inet_ntop($bytes);
        }

        foreach (self::NOT_PUBLIC as [$network, $bits]) {
            if (self::inRange($bytes, (string) inet_pton($network), $bits)) {
                return null;
            }
        }

        return $ip;
    }

    /**
     * IPv4 addresses are cached one by one. IPv6 addresses are cached by their
     * /64, the block one connection usually gets, so a visitor who changes
     * address inside it doesn't use up a lookup each time.
     */
    public static function cacheKey(string $ip): string
    {
        $bytes = (string) inet_pton($ip);

        return strlen($bytes) === 16 ? bin2hex(substr($bytes, 0, 8)).'/64' : $ip;
    }

    private static function inRange(string $address, string $network, int $bits): bool
    {
        if (strlen($address) !== strlen($network)) {
            return false;
        }

        $whole = intdiv($bits, 8);

        if (substr($address, 0, $whole) !== substr($network, 0, $whole)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($address[$whole]) & $mask) === (ord($network[$whole]) & $mask);
    }
}
