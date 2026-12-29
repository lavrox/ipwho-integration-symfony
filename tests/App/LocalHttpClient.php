<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** The real HTTP client, pointed at a local stand-in server. */
final class LocalHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    public static int $port = 0;

    public static function create(): self
    {
        return new self(HttpClient::create());
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $url = str_replace('https://api.ipwho.org', 'http://127.0.0.1:'.self::$port, $url);

        return $this->client->request($method, $url, $options);
    }
}
