<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests;

use Ipwho\Symfony\Tests\App\LocalHttpClient;

/**
 * The real HTTP client against a local stand-in server, for what a mock client
 * can't show: the time limit, redirects and the headers sent.
 */
class TransportTest extends TestCase
{
    /** @var resource|null */
    private $server;

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $this->log = (string) tempnam(sys_get_temp_dir(), 'ipwho');
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['IPWHO_SERVER_LOG' => $this->log] + getenv(),
        );

        for ($try = 0; $try < 100; $try++) {
            if ($connection = @fsockopen('127.0.0.1', $port)) {
                fclose($connection);
                break;
            }

            usleep(50_000);
        }

        LocalHttpClient::$port = $port;
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        unlink($this->log);

        parent::tearDown();
    }

    /** @return list<array{uri: string, key: ?string, agent: ?string}> */
    private function received(): array
    {
        return array_map(
            fn (string $line) => json_decode($line, true),
            file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        );
    }

    public function test_the_key_goes_in_a_header(): void
    {
        $this->boot(['http_client' => 'test.local']);

        $this->assertSame('DE', $this->json('91.0.0.1')['countryCode']);
        $this->assertSame([[
            'uri' => '/ip/91.0.0.1?get=geoLocation,timezone,currency,security',
            'key' => 'test-key',
            'agent' => 'ipwho-symfony/0.1.0',
        ]], $this->received());
    }

    public function test_redirects_are_not_followed(): void
    {
        $this->boot(['http_client' => 'test.local']);

        $this->assertSame('http_302', $this->json('91.0.0.2')['error']);
        $this->assertCount(1, $this->received());
    }

    public function test_a_slow_api_is_given_up_on(): void
    {
        $this->boot(['http_client' => 'test.local', 'timeout' => 0.3]);
        $started = microtime(true);

        $this->assertSame('timeout', $this->json('91.0.0.3')['error']);
        $this->assertLessThan(1.5, microtime(true) - $started);
    }
}
