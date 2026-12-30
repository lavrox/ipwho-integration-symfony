<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests;

use Closure;
use Ipwho\Symfony\CacheStore;
use Ipwho\Symfony\LookupClient;
use Ipwho\Symfony\Reporter;
use Ipwho\Symfony\Tests\App\FakeApi;
use Psr\Cache\CacheItemInterface;
use Ipwho\Symfony\Tests\App\TestLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;

/** How requests in different processes share the cache, a lock and the pauses. */
class SharingTest extends TestCase
{
    private ArrayAdapter $pool;

    private LockFactory $locks;

    /** @var list<SharedLockInterface> Locks a test holds as if it were another request. */
    private array $held = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->pool = new ArrayAdapter(); // serialises, like a shared cache
        $this->locks = new LockFactory(new FlockStore());
    }

    protected function tearDown(): void
    {
        foreach ($this->held as $lock) {
            $lock->release();
        }

        parent::tearDown();
    }

    private function holdLock(string $ip): SharedLockInterface
    {
        $lock = $this->locks->createLock(LookupClient::entryKey($ip).':lock', 30);
        $this->assertTrue($lock->acquire(false));

        return $this->held[] = $lock;
    }

    private function client(Closure $transport, float $timeout = 1.5, ?Closure $sleep = null): LookupClient
    {
        return new LookupClient(
            'test-key',
            $transport,
            new CacheStore($this->pool, $this->locks),
            $timeout,
            86400,
            10000,
            static function (): void {},
            static fn (): float => (float) Clock::get()->now()->format('U.u'),
            $sleep ?? static function (int $microseconds): void {
                usleep($microseconds);
            },
        );
    }

    private function answering(int &$calls): Closure
    {
        return static function () use (&$calls): array {
            $calls++;

            return [200, (string) json_encode(FakeApi::germany())];
        };
    }

    public function test_a_request_waits_for_the_one_already_looking_the_address_up(): void
    {
        $theirs = 0;
        $mine = 0;
        $lock = $this->holdLock('91.0.0.1');
        $other = $this->client($this->answering($theirs));

        $client = $this->client($this->answering($mine), sleep: function () use ($lock, $other): void {
            $lock->release();
            $other->find('91.0.0.1');
        });

        $this->assertSame('DE', $client->find('91.0.0.1')->countryCode);
        $this->assertSame([1, 0], [$theirs, $mine]);
    }

    public function test_waiting_stops_at_the_time_limit(): void
    {
        $calls = 0;
        $this->holdLock('91.0.0.1');
        $started = microtime(true);

        $visitor = $this->client($this->answering($calls), timeout: 0.2)->find('91.0.0.1');

        $this->assertSame('timeout', $visitor->error);
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertSame(0, $calls);
    }

    public function test_a_known_answer_is_served_without_waiting_while_another_request_refreshes_it(): void
    {
        $calls = 0;
        $client = $this->client($this->answering($calls));
        $client->find('91.0.0.1');
        $this->clock->sleep(25 * 3600);
        $this->holdLock('91.0.0.1');

        $this->assertSame('DE', $client->find('91.0.0.1')->countryCode);
        $this->assertSame(1, $calls);
    }

    public function test_a_late_burst_refusal_does_not_cut_a_longer_pause(): void
    {
        $calls = 0;
        $client = null;
        $client = $this->client(function (string $url) use (&$client, &$calls): array {
            $calls++;

            if (str_contains($url, '91.0.0.1?')) {
                // While this one is in flight, another is told the day's lookups are used up.
                $client->find('91.0.0.2');

                return [429, '{"error":"burst_limit_exceeded"}'];
            }

            return [429, '{"error":"rate_limit_exceeded"}'];
        });

        $client->find('91.0.0.1');
        $this->clock->sleep(2);

        $this->assertSame('rate_limit_exceeded', $client->find('91.0.0.3')->error);
        $this->assertSame(2, $calls);
    }

    public function test_a_lock_store_that_is_down_does_not_stop_lookups(): void
    {
        // What a Memcached lock store can do when its server is down: say the lock is taken.
        $locks = new LockFactory(new class implements PersistingStoreInterface
        {
            public function save(Key $key): void
            {
                throw new LockConflictedException();
            }

            public function delete(Key $key): void {}

            public function exists(Key $key): bool
            {
                return false;
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                throw new LockConflictedException();
            }
        });
        // With a cache that works, and with one that only says no.
        $pools = [new ArrayAdapter(), new class extends ArrayAdapter
        {
            public function save(CacheItemInterface $item): bool
            {
                return false;
            }
        }];

        foreach ($pools as $pool) {
            TestLogger::$records = [];
            $calls = 0;
            $slept = 0;
            $client = new LookupClient(
                'test-key',
                $this->answering($calls),
                new CacheStore($pool, $locks, new Reporter(new TestLogger())),
                1.5,
                86400,
                10000,
                static function (): void {},
                static fn (): float => (float) Clock::get()->now()->format('U.u'),
                static function () use (&$slept): void {
                    $slept++;
                },
            );

            $this->assertSame('DE', $client->find('91.0.0.1')->countryCode);
            $this->assertSame([1, 0], [$calls, $slept]);
            $this->assertSame(['ipwho: the cache or its lock store is not working; lookups are still made'], TestLogger::ours());
        }
    }

    public function test_a_broken_cache_does_not_fail_the_request(): void
    {
        $this->boot(['cache' => 'test.broken_pool']);

        $this->assertSame('DE', $this->json('91.0.0.1')['countryCode']);
        $this->assertContains('ipwho: the cache or its lock store is not working; lookups are still made', TestLogger::ours());
    }
}
