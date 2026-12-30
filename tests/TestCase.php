<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests;

use Ipwho\Symfony\Tests\App\FakeApi;
use Ipwho\Symfony\Tests\App\TestKernel;
use Ipwho\Symfony\Tests\App\TestListener;
use Ipwho\Symfony\Tests\App\TestLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected MockClock $clock;

    protected ?TestKernel $kernel = null;

    /** @var list<string> */
    private array $dirs = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        Clock::set($this->clock);
        FakeApi::$calls = [];
        FakeApi::$reply = null;
        TestLogger::$records = [];
        TestLogger::$broken = false;
        TestListener::$onFailure = null;
        TestListener::$onRefusal = null;
        TestListener::$onRequest = null;
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
        (new Filesystem())->remove($this->dirs);
        Clock::set(new NativeClock());
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    /** @param array<string, mixed> $config Added to, or replacing, the test config. */
    protected function boot(array $config = []): TestKernel
    {
        $this->dirs[] = $dir = sys_get_temp_dir().'/ipwho-'.bin2hex(random_bytes(8));
        mkdir($dir);
        $this->kernel?->shutdown();
        $config += ['api_key' => 'test-key', 'http_client' => 'test.api'];

        if ($config['api_key'] === false) {
            unset($config['api_key']); // the bundle's own default
        }

        $this->kernel = new TestKernel($config, $dir);
        $this->kernel->boot();

        return $this->kernel;
    }

    protected function visit(?string $ip, string $path = '/', string $method = 'GET'): Response
    {
        $this->kernel ?? $this->boot();
        $server = $ip === null ? [] : ['HTTP_X_FORWARDED_FOR' => $ip];
        $request = Request::create($path, $method, server: $server);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /** @return array<string, mixed> */
    protected function json(?string $ip, string $path = '/'): array
    {
        $response = $this->visit($ip, $path);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }

    /** The errors Symfony logged for failed requests. */
    protected function thrown(): array
    {
        return array_values(array_filter(array_column(TestLogger::$records, 'exception')));
    }
}
