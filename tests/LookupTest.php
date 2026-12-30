<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests;

use InvalidArgumentException;
use Ipwho\Symfony\Event\LookupFailedEvent;
use Ipwho\Symfony\Tests\App\FakeApi;
use Ipwho\Symfony\Tests\App\FixedIp;
use Ipwho\Symfony\Tests\App\SkipHealth;
use Ipwho\Symfony\Tests\App\TestKernel;
use Ipwho\Symfony\Tests\App\TestListener;
use Ipwho\Symfony\Tests\App\TestLogger;
use RuntimeException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

class LookupTest extends TestCase
{
    public function test_it_sets_country_currency_time_zone_and_vpn_and_tor_flags(): void
    {
        $body = $this->json('91.0.0.1');

        $this->assertSame('91.0.0.1', $body['ip']);
        $this->assertSame('DE', $body['countryCode']);
        $this->assertSame('Germany', $body['country']);
        $this->assertTrue($body['isEU']);
        $this->assertSame('EUR', $body['currency']);
        $this->assertSame('Europe/Berlin', $body['timezone']);
        $this->assertFalse($body['isVpn']);
        $this->assertFalse($body['isTor']);
        $this->assertNull($body['error']);
        $this->assertSame('40211', $body['data']['geoLocation']['postal_Code']); // the API's own key names
        $this->assertArrayNotHasKey('current_time', $body['data']['timezone']);
    }

    public function test_an_address_with_no_known_country_gives_nulls_not_in_the_eu(): void
    {
        // The shape returned for 2606:4700:4700::1111 on 29 December 2026.
        FakeApi::$reply = fn () => FakeApi::json(200, ['success' => true, 'data' => [
            'currency' => null,
            'geoLocation' => ['countryCode' => null, 'country' => null, 'is_in_eu' => true],
        ]]);

        $body = $this->json('2606:4700:4700::1111');

        foreach (['countryCode', 'isEU', 'currency', 'timezone', 'isVpn', 'error'] as $field) {
            $this->assertNull($body[$field], $field);
        }
    }

    public function test_it_sends_the_key_in_a_header_only_and_refuses_redirects(): void
    {
        $this->visit('91.0.0.1');
        ['url' => $url, 'options' => $options] = FakeApi::$calls[0];

        $this->assertSame('https://api.ipwho.org/ip/91.0.0.1?get=geoLocation,timezone,currency,security', $url);
        $this->assertSame(['X-API-Key: test-key'], $options['normalized_headers']['x-api-key']);
        $this->assertSame(['User-Agent: ipwho-symfony/0.1.0'], $options['normalized_headers']['user-agent']);
        $this->assertSame(0, $options['max_redirects']);
        $this->assertEquals(1.5, $options['max_duration']);
    }

    public function test_the_key_is_read_from_the_environment_by_default(): void
    {
        $_SERVER['IPWHO_API_KEY'] = $_ENV['IPWHO_API_KEY'] = 'env-key';

        try {
            $this->boot(['api_key' => false]);
            $this->visit('91.0.0.1');
            $this->assertSame(['X-API-Key: env-key'], FakeApi::$calls[0]['options']['normalized_headers']['x-api-key']);
        } finally {
            unset($_SERVER['IPWHO_API_KEY'], $_ENV['IPWHO_API_KEY']);
        }
    }

    public function test_repeat_requests_from_one_address_make_one_lookup_even_in_a_new_process(): void
    {
        $kernel = $this->boot();
        $this->json('91.0.0.1');
        $this->json('91.0.0.1');

        // Under PHP-FPM nothing but the cache survives a request.
        $kernel->shutdown();
        $this->kernel = new TestKernel(['api_key' => 'test-key', 'http_client' => 'test.api'], $kernel->getProjectDir());

        $this->assertSame('DE', $this->json('91.0.0.1')['countryCode']);
        $this->assertCount(1, FakeApi::$calls);
    }

    public function test_it_looks_an_address_up_again_when_the_cache_time_is_over(): void
    {
        $this->visit('91.0.0.1');
        $this->clock->sleep(23 * 3600);
        $this->visit('91.0.0.1');
        $this->assertCount(1, FakeApi::$calls);

        $this->clock->sleep(2 * 3600);
        $this->visit('91.0.0.1');
        $this->assertCount(2, FakeApi::$calls);
    }

    public function test_it_keeps_at_most_max_entries_addresses(): void
    {
        $this->boot(['max_entries' => 1]);

        $this->visit('91.0.0.1');
        $this->visit('91.0.0.2');
        $this->visit('91.0.0.1');

        $this->assertCount(3, FakeApi::$calls);
    }

    public function test_an_address_that_was_refreshed_still_counts_towards_max_entries(): void
    {
        $this->boot(['max_entries' => 1]);

        $this->visit('91.0.0.1');
        $this->clock->sleep(6 * 86400);
        $this->visit('91.0.0.1');
        $this->clock->sleep(6 * 86400);
        $this->visit('91.0.0.2');
        $this->visit('91.0.0.1');

        $this->assertCount(4, FakeApi::$calls);
    }

    public function test_private_reserved_and_broken_addresses_are_not_sent(): void
    {
        $addresses = [null, '10.0.0.1', '192.168.1.5', '::1', 'fd00::1', '::ffff:127.0.0.1', 'garbage',
            '192.0.2.1', '198.51.100.7', '203.0.113.9', '2001:db8::1', '64:ff9b::5b00:1'];

        foreach ($addresses as $ip) {
            $this->assertSame('no_public_ip', $this->json($ip)['error'], (string) $ip);
        }

        $this->assertSame([], FakeApi::$calls);
    }

    public function test_it_cleans_ports_and_ipv4_written_as_ipv6(): void
    {
        $this->assertSame('91.0.0.1', $this->json('91.0.0.1:5555')['ip']);
        $this->assertSame('91.0.0.2', $this->json('::ffff:91.0.0.2')['ip']);
        $this->assertSame('2a02:8100::1', $this->json('[2a02:8100::1]:443')['ip']);
    }

    public function test_ipv6_addresses_in_one_64_share_a_lookup_each_keeping_its_own_ip(): void
    {
        $this->assertSame('2a02:8100:1:2::1', $this->json('2a02:8100:1:2::1')['ip']);
        $second = $this->json('2a02:8100:0001:0002:ffff:ffff:ffff:ffff');
        $this->assertSame('2a02:8100:0001:0002:ffff:ffff:ffff:ffff', $second['ip']);
        $this->assertSame('DE', $second['countryCode']);
        $this->assertCount(1, FakeApi::$calls);

        $this->json('2a02:8100:1:3::1');
        $this->json('2a02:8100::1');
        $this->assertCount(3, FakeApi::$calls);
    }

    public function test_a_visitor_cannot_pick_their_address_past_the_trusted_proxy(): void
    {
        $this->assertSame('91.0.0.1', $this->json('8.8.4.4, 91.0.0.1')['ip']);
    }

    public function test_a_forwarded_header_from_an_untrusted_caller_is_ignored(): void
    {
        $this->boot();
        $request = Request::create('/', server: ['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_FOR' => '91.0.0.1']);

        $body = json_decode((string) $this->kernel->handle($request)->getContent(), true);

        $this->assertSame('no_public_ip', $body['error']);
        $this->assertSame([], FakeApi::$calls);
    }

    public function test_a_custom_ip_resolver_and_skip_service(): void
    {
        $this->boot(['ip_resolver' => FixedIp::class, 'skip' => SkipHealth::class]);

        $this->assertSame('91.0.0.9', $this->json(null)['ip']);
        $this->assertSame('skipped', $this->json(null, '/health')['error']);
        $this->assertCount(1, FakeApi::$calls);
    }

    public function test_failures_never_fail_the_request_and_say_why(): void
    {
        $cases = [
            'not_found' => fn () => FakeApi::json(404, ['success' => false, 'message' => 'Reserved range/Invalid IP address']),
            'invalid_api_key' => fn () => FakeApi::json(401, ['error' => 'invalid_api_key']),
            'missing_entitlement' => fn () => FakeApi::json(403, ['error' => 'missing_entitlement']),
            'rate_limit_exceeded' => fn () => FakeApi::json(429, ['error' => 'rate_limit_exceeded']),
            'runtime_unavailable' => fn () => FakeApi::json(503, ['error' => 'runtime_unavailable']),
            'http_500' => fn () => FakeApi::json(500, ['success' => false, 'message' => 'lookup error']),
            'http_302' => fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'https://example.com']]),
            'http_404' => fn () => new MockResponse('<html>not found</html>', ['http_code' => 404]),
            'bad_response' => fn () => new MockResponse('<html>'),
            'network_error' => fn () => throw new TransportException('connection refused'),
        ];
        $seen = [];
        TestListener::$onFailure = function (LookupFailedEvent $event) use (&$seen): void {
            $seen[] = $event->code;
        };
        $number = 1;

        foreach ($cases as $code => $reply) {
            FakeApi::$reply = $reply;
            $this->clock->sleep(120); // past any pause
            $body = $this->json('91.0.0.'.$number++);
            $this->assertSame($code, $body['error']);
            $this->assertNull($body['countryCode'], $code);
            $this->assertNull($body['data'], $code);
        }

        $this->assertSame(array_values(array_diff(array_keys($cases), ['not_found'])), $seen);
    }

    public function test_a_failure_is_tried_again_after_a_minute(): void
    {
        FakeApi::$reply = fn ($url, $number) => $number === 1 ? FakeApi::json(500, []) : FakeApi::json(200, FakeApi::germany());

        $this->assertSame('http_500', $this->json('91.0.0.1')['error']);
        $this->assertSame('http_500', $this->json('91.0.0.1')['error']);
        $this->assertCount(1, FakeApi::$calls);

        $this->clock->sleep(61);
        $this->assertSame('DE', $this->json('91.0.0.1')['countryCode']);
    }

    public function test_three_timeouts_or_network_errors_in_a_row_pause_lookups_for_a_few_seconds(): void
    {
        foreach ([1 => [TimeoutException::class, 'timeout'], 2 => [TransportException::class, 'network_error']] as $block => [$error, $code]) {
            $down = fn () => throw new $error('no answer');
            $fails = fn (int $host) => $this->assertSame($code, $this->json("91.0.{$block}.{$host}")['error'], (string) $host);
            $works = fn (int $host) => $this->assertSame('DE', $this->json("91.0.{$block}.{$host}")['countryCode'], (string) $host);

            $this->clock->sleep(120);
            FakeApi::$reply = null;
            $works(9);
            $this->clock->sleep(25 * 3600);
            FakeApi::$calls = [];

            // Two failures, then an answer: the count starts again.
            FakeApi::$reply = $down;
            $fails(1);
            $fails(2);
            FakeApi::$reply = null;
            $works(3);

            FakeApi::$reply = $down;
            $fails(4);
            $fails(5);
            $fails(6);
            $this->assertCount(6, FakeApi::$calls, $code);
            $fails(7); // paused: not sent
            $works(9); // a known answer is still used
            $this->assertCount(6, FakeApi::$calls, $code);

            // After the pause, one more failure pauses again.
            $this->clock->sleep(6);
            $fails(7);
            $fails(8);
            $this->assertCount(7, FakeApi::$calls, $code);

            $this->clock->sleep(6);
            FakeApi::$reply = null;
            $works(8);
            FakeApi::$reply = $down;
            $fails(10);
            FakeApi::$reply = null;
            $works(11);
            $this->assertCount(10, FakeApi::$calls, $code);
        }
    }

    public function test_after_a_refusal_it_stops_calling_for_a_minute(): void
    {
        foreach ([1 => 401, 2 => 403, 3 => 429] as $block => $status) {
            $this->clock->sleep(120);
            FakeApi::$calls = [];
            FakeApi::$reply = fn () => FakeApi::json($status, ['error' => 'rate_limit_exceeded']);

            $this->json("91.0.{$block}.1");
            $this->assertSame('rate_limit_exceeded', $this->json("91.0.{$block}.2")['error']);
            $this->assertCount(1, FakeApi::$calls, (string) $status);

            $this->clock->sleep(61);
            $this->json("91.0.{$block}.2");
            $this->assertCount(2, FakeApi::$calls, (string) $status);
        }
    }

    public function test_after_a_burst_limit_it_calls_again_about_a_second_later(): void
    {
        FakeApi::$reply = fn ($url, $number) => $number === 1
            ? FakeApi::json(429, ['error' => 'burst_limit_exceeded'])
            : FakeApi::json(200, FakeApi::germany());

        $this->json('91.0.0.1');
        $this->clock->sleep(2);
        $this->assertSame('DE', $this->json('91.0.0.1')['countryCode']);
    }

    public function test_a_known_country_is_kept_when_a_later_lookup_fails_or_is_refused(): void
    {
        foreach ([500 => '91.0.1.1', 429 => '91.0.2.1'] as $status => $ip) {
            FakeApi::$reply = null;
            $this->clock->sleep(120);
            $this->assertSame('DE', $this->json($ip)['countryCode']);

            FakeApi::$reply = fn () => FakeApi::json($status, ['error' => 'rate_limit_exceeded']);
            $this->clock->sleep(25 * 3600);

            foreach ([1, 2, 3] as $try) {
                $body = $this->json($ip);
                $this->assertSame('DE', $body['countryCode'], "{$status}, try {$try}");
                $this->assertNull($body['error']);
                $this->clock->sleep(61);
            }
        }
    }

    public function test_nothing_logged_or_dispatched_contains_the_key(): void
    {
        $this->boot(['api_key' => 'secret-key-123']);
        FakeApi::$reply = fn ($url, $number) => $number === 1
            ? throw new TransportException('bad header: secret-key-123')
            : FakeApi::json(500, ['error' => 'secret-key-123']);
        $seen = [];
        TestListener::$onFailure = function (LookupFailedEvent $event) use (&$seen): void {
            $seen[] = $event->code.' '.$event->message;
        };

        $this->assertSame('network_error', $this->json('91.0.0.1')['error']);
        $this->assertSame('http_500', $this->json('91.0.0.2')['error']);

        $this->assertCount(2, $seen);
        $this->assertCount(2, TestLogger::ours());
        $this->assertStringNotContainsString('secret-key-123', implode(' ', $seen).implode(' ', array_column(TestLogger::$records, 'message')));
    }

    public function test_a_broken_listener_or_logger_does_not_fail_the_request(): void
    {
        FakeApi::$reply = fn () => FakeApi::json(500, []);
        TestLogger::$broken = true;
        TestListener::$onFailure = fn () => throw new RuntimeException('listener down');

        $this->assertSame('http_500', $this->json('91.0.0.1')['error']);
    }

    public function test_it_warns_once_when_a_forwarded_request_has_no_public_address(): void
    {
        $this->json(null);
        $this->assertSame([], TestLogger::ours()); // local development: nothing forwarded, nothing to say

        $this->json('10.0.0.1');
        $this->json('10.0.0.2');

        $this->assertCount(1, TestLogger::ours());
        $this->assertStringContainsString('trusted_proxies', TestLogger::ours()[0]);
    }

    public function test_wrong_config_fails_when_the_app_is_built(): void
    {
        $mistakes = [
            ['timeout' => '1.5'], ['timeout' => 0], ['cache_ttl' => '50'], ['cache_ttl' => -1],
            ['max_entries' => 0], ['unknown_country' => 'deny'], ['refusal_status' => 200],
            ['block_countries' => ['Germany']], ['block_countries' => ['UK']], ['block_countries' => ['EU']],
            ['block_countries' => 'DE'], ['allow_countries' => []], ['api_kye' => 'x'],
        ];

        foreach ($mistakes as $mistake) {
            try {
                $this->boot($mistake);
                $this->fail('accepted: '.json_encode($mistake));
            } catch (InvalidArgumentException|\Symfony\Component\Config\Definition\Exception\Exception) {
                $this->addToAssertionCount(1);
                $this->kernel = null;
            }
        }
    }

    public function test_the_app_builds_without_a_key_and_fails_on_first_use(): void
    {
        foreach ([null, '  ', "two\nlines"] as $key) {
            $this->boot(['api_key' => $key]);
            TestLogger::$records = [];

            $this->assertSame(500, $this->visit('91.0.0.1')->getStatusCode());
            $this->assertInstanceOf(InvalidArgumentException::class, $this->thrown()[0] ?? null);
        }

        $this->assertSame([], FakeApi::$calls);
    }
}
