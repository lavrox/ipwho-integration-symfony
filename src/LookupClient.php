<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\Clock\Clock;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Looks addresses up and remembers the answers.
 *
 * Under PHP-FPM every request may be a new process, so everything that must
 * outlive a request (answers, pauses, the lock that lets requests share one
 * lookup) is kept in the cache.
 */
final class LookupClient
{
    public const VERSION = '0.1.0';

    private const URL = 'https://api.ipwho.org/ip/';

    private const FIELDS = 'geoLocation,timezone,currency,security';

    private const PREFIX = 'ipwho.1.'; // PSR-6 keys can't hold ":"

    /** How much longer than cache_ttl an old answer is kept, for when a refresh fails. */
    private const KEEP = 7 * 86400;

    /** How long a failed lookup is not tried again. */
    private const RETRY = 60;

    /** After this many lookups in a row with no answer, no lookup starts for a while. */
    private const NETWORK_FAILURES = 3;

    private const NETWORK_PAUSE = 5;

    /**
     * @param  Closure(string, array<string, string>, float): array{0: int, 1: string}  $transport
     * @param  Closure(string, ?int, string): void  $report
     * @param  Closure(): float  $clock  The time of day, in seconds.
     * @param  Closure(int): void  $sleep  Waits, in microseconds.
     */
    public function __construct(
        #[SensitiveParameter] private readonly string $apiKey,
        private readonly Closure $transport,
        private readonly CacheStore $store,
        private readonly float $timeout,
        private readonly int $cacheTtl,
        private readonly int $maxEntries,
        private readonly Closure $report,
        private readonly Closure $clock,
        private readonly Closure $sleep,
    ) {}

    /** How the bundle builds the client, on the first lookup: a wrong key fails there. */
    public static function create(
        #[SensitiveParameter] ?string $apiKey,
        HttpClientInterface $http,
        CacheStore $store,
        float $timeout,
        int $cacheTtl,
        int $maxEntries,
        Reporter $reporter,
    ): self {
        $key = trim((string) $apiKey);

        if ($key === '') {
            throw new InvalidArgumentException('ipwho: set IPWHO_API_KEY (or "ipwho.api_key"). Free key: https://www.ipwho.org/free-plan');
        }

        // The message must not repeat the key.
        if (preg_match('/^[\x21-\x7e]+$/D', $key) !== 1) {
            throw new InvalidArgumentException('ipwho: the API key has a space or control character in it');
        }

        if (! ($timeout > 0 && $timeout <= 60)) {
            throw new InvalidArgumentException('ipwho: timeout must be a number of seconds, more than 0 and at most 60');
        }

        if ($cacheTtl < 0 || $maxEntries < 1) {
            throw new InvalidArgumentException('ipwho: cache_ttl must be at least 0 and max_entries at least 1');
        }

        return new self(
            $key,
            static function (string $url, #[SensitiveParameter] array $headers, float $timeout) use ($http): array {
                $response = $http->request('GET', $url, [
                    'headers' => $headers,
                    // A redirect is refused so the key can't be sent anywhere else.
                    'max_redirects' => 0,
                    'timeout' => $timeout,          // longest silence
                    'max_duration' => $timeout,     // longest whole call
                ]);

                return [$response->getStatusCode(), $response->getContent(false)];
            },
            $store,
            $timeout,
            $cacheTtl,
            $maxEntries,
            $reporter->report(...),
            static fn (): float => (float) Clock::get()->now()->format('U.u'),
            static function (int $microseconds): void {
                usleep($microseconds);
            },
        );
    }

    /** The cache key that an address's answer is kept under. */
    public static function entryKey(string $ip): string
    {
        return self::PREFIX.'ip.'.hash('sha256', IpAddress::cacheKey($ip));
    }

    /** Looks up a public address. It does not throw. */
    public function find(string $ip): IpInfo
    {
        $key = self::entryKey($ip);
        $entry = $this->read($key);

        if ($this->isFresh($entry)) {
            return $this->restore($ip, $entry);
        }

        // The last real answer. It is used when a new lookup can't be made, so a
        // failure doesn't turn a known country into an unknown one.
        $known = ($entry['known'] ?? false) ? $this->restore($ip, $entry) : null;
        $started = hrtime(true);
        $waited = 0.0;
        $probed = false;

        do {
            if (($code = $this->pauseCode()) !== null) {
                return $known ?? new IpInfo($ip, error: $code);
            }

            // Requests for one address that arrive together share one lookup.
            $release = $this->store->lock($key.':lock', (int) ceil($this->timeout) + 5);

            if ($release !== null) {
                try {
                    // Another request may have finished while this one got here.
                    $entry = $this->read($key);

                    return $this->isFresh($entry)
                        ? $this->restore($ip, $entry)
                        : $this->fetch($ip, $key, $entry, max(min(0.05, $this->timeout), $this->timeout - $waited));
                } finally {
                    $release();
                }
            }

            // A store that is down can refuse a lock just as a busy one does.
            // Then nobody is looking the address up, so this request does.
            if (! $probed) {
                $probed = true;

                if (! $this->store->works(self::PREFIX.'probe.'.bin2hex(random_bytes(8)))) {
                    return $this->fetch($ip, $key, $entry, $this->timeout);
                }
            }

            // Someone else is refreshing it, and there is an answer to use meanwhile.
            if ($known !== null) {
                return $known;
            }

            ($this->sleep)(25_000);
            $entry = $this->read($key);

            if ($this->isFresh($entry)) {
                return $this->restore($ip, $entry);
            }

            $waited = (hrtime(true) - $started) / 1e9;
        } while ($waited < $this->timeout);

        return new IpInfo($ip, error: 'timeout');
    }

    /** Says once a day that a forwarded request had no public address. */
    public function warnNoPublicIp(): void
    {
        if ($this->store->add(self::PREFIX.'warned', 1, 86400)) {
            ($this->report)('no_public_ip', null, 'ipwho: no public address for a forwarded request. Check framework.trusted_proxies or your ip_resolver.');
        }
    }

    /** @return array<string, string> Keeps the key out of dumps. */
    public function __debugInfo(): array
    {
        return ['apiKey' => '(hidden)'];
    }

    /** @param array<string, mixed>|null $entry The expired entry, if there is one. */
    private function fetch(string $ip, string $key, ?array $entry, float $timeout): IpInfo
    {
        $headers = [
            // The key goes in a header, never in the URL.
            'X-API-Key' => $this->apiKey,
            'User-Agent' => 'ipwho-symfony/'.self::VERSION,
        ];
        $started = hrtime(true);

        try {
            [$status, $raw] = ($this->transport)(self::URL.$ip.'?get='.self::FIELDS, $headers, $timeout);
        } catch (Throwable $error) {
            // The error is not passed on: it could carry request details.
            $late = $error instanceof TimeoutExceptionInterface
                || (hrtime(true) - $started) / 1e9 >= $timeout * 0.95;
            $code = $late ? 'timeout' : 'network_error';

            // A stuck DNS resolver can hold a request well past the time limit,
            // so while it lasts visitors don't all try. One slow lookup is not
            // enough: during a pause, block rules let new visitors through.
            if ($this->store->increment(self::PREFIX.'failures') >= self::NETWORK_FAILURES) {
                $this->pause('pause_net', $code, self::NETWORK_PAUSE);
            }

            return $this->fail($ip, $key, $entry, $code, null);
        }

        // Any answer ends the run of failures.
        $this->store->forget(self::PREFIX.'failures');

        $body = json_decode($raw, true);
        $body = is_array($body) ? $body : [];

        if ($status === 200 && ($body['success'] ?? null) === true && is_array($body['data'] ?? null)) {
            $data = $body['data'];

            // current_time is the time of the lookup; kept in a cache it would be wrong.
            if (is_array($data['timezone'] ?? null)) {
                unset($data['timezone']['current_time']);
            }

            return $this->answer($ip, $key, $entry, $data, null);
        }

        // Only the API's own "no such address" reply counts. Any other 404 (a
        // proxy or routing fault) is a failure that is tried again.
        if ($status === 404 && ($body['success'] ?? null) === false) {
            return $this->answer($ip, $key, $entry, null, 'not_found');
        }

        $code = $body['error'] ?? null;

        if (! is_string($code) || preg_match('/^\w{1,64}$/D', $code) !== 1 || str_contains($code, $this->apiKey)) {
            $code = $status === 200 ? 'bad_response' : "http_{$status}";
        }

        return $this->fail($ip, $key, $entry, $code, $status);
    }

    /**
     * @param  array<string, mixed>|null  $entry
     * @param  array<string, mixed>|null  $data
     */
    private function answer(string $ip, string $key, ?array $entry, ?array $data, ?string $error): IpInfo
    {
        $this->write($key, $entry, [
            'until' => $this->now() + $this->cacheTtl,
            'known' => true,
            'data' => $data,
            'error' => $error,
        ], $this->cacheTtl + self::KEEP);

        return new IpInfo($ip, $data, $error);
    }

    /** @param array<string, mixed>|null $entry */
    private function fail(string $ip, string $key, ?array $entry, string $code, ?int $status): IpInfo
    {
        $refused = in_array($status, [401, 403, 429], true);
        $known = ($entry['known'] ?? false) ? $entry : null;

        if ($refused) {
            $burst = $code === 'burst_limit_exceeded';
            $this->pause($burst ? 'pause_burst' : 'pause', $code, $burst ? 1 : self::RETRY);
        } elseif ($known !== null) {
            $this->write($key, $entry, ['until' => $this->now() + self::RETRY] + $known, $this->cacheTtl + self::KEEP);
        } else {
            $this->write($key, $entry, [
                'until' => $this->now() + self::RETRY,
                'known' => false,
                'data' => null,
                'error' => $code,
            ], self::RETRY + 1);
        }

        ($this->report)($code, $status, 'ipwho: lookup failed ('.$code.($status === null ? '' : ", HTTP {$status}").')');

        return $known !== null ? $this->restore($ip, $known) : new IpInfo($ip, error: $code);
    }

    /**
     * Stops calling for a while. Each kind of pause has its own cache key, so a
     * short one arriving late can never cut a longer one.
     */
    private function pause(string $name, string $code, int $seconds): void
    {
        $this->store->put(self::PREFIX.$name, ['until' => $this->now() + $seconds, 'code' => $code], $seconds + 1);
    }

    private function pauseCode(): ?string
    {
        foreach (['pause', 'pause_burst', 'pause_net'] as $name) {
            $pause = $this->read(self::PREFIX.$name);

            if ($this->isFresh($pause)) {
                return $pause['code'];
            }
        }

        return null;
    }

    /**
     * Stores an entry. A new one takes the next of maxEntries slots and drops
     * whatever had that slot before, which bounds the cache in any store.
     *
     * @param  array<string, mixed>|null  $before  The entry being replaced.
     * @param  array<string, mixed>  $value
     */
    private function write(string $key, ?array $before, array $value, int $seconds): void
    {
        if ($before === null) {
            $number = $this->store->increment(self::PREFIX.'next') % $this->maxEntries;
            $slot = self::PREFIX.'slot.'.$number;
            $old = $this->store->get($slot);

            // Only if the old one still belongs here: it may have expired and
            // come back with another slot.
            if (is_string($old) && $old !== $key && ($this->read($old)['slot'] ?? null) === $number) {
                $this->store->forget($old);
            }

            // The slot records are kept for good: there are only maxEntries of them.
            $this->store->put($slot, $key, null);
            $value['slot'] = $number;
        } else {
            $value['slot'] = $before['slot'] ?? null;
        }

        $this->store->put($key, $value, $seconds);
    }

    /** @return array<string, mixed>|null */
    private function read(string $key): ?array
    {
        $value = $this->store->get($key);

        return is_array($value) ? $value : null;
    }

    /** @param array<string, mixed>|null $entry */
    private function isFresh(?array $entry): bool
    {
        return $entry !== null && $entry['until'] > $this->now();
    }

    /**
     * Addresses in one IPv6 block share an answer, so this visitor's own is put on it.
     *
     * @param  array<string, mixed>  $entry
     */
    private function restore(string $ip, array $entry): IpInfo
    {
        return new IpInfo($ip, $entry['data'], $entry['error']);
    }

    private function now(): float
    {
        return ($this->clock)();
    }
}
