<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Closure;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class FakeApi
{
    /** @var list<array{url: string, options: array<string, mixed>}> */
    public static array $calls = [];

    /** @var Closure|null fn (string $url, int $number): MockResponse */
    public static ?Closure $reply = null;

    public static function create(): HttpClientInterface
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::$calls[] = ['url' => $url, 'options' => $options];

            return self::$reply !== null
                ? (self::$reply)($url, count(self::$calls))
                : self::json(200, self::germany());
        });
    }

    public static function json(int $status, mixed $body): MockResponse
    {
        return new MockResponse((string) json_encode($body), ['http_code' => $status]);
    }

    /** A reply captured from GET /ip/91.0.0.1?get=geoLocation,timezone,currency,security */
    public static function germany(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../reply-91.0.0.1.json'), true);
    }
}
