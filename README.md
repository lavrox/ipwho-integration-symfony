# ipwho/symfony

IP geolocation bundle for [Symfony](https://symfony.com), using the [IPWho.org](https://www.ipwho.org) IP geolocation API. Install it and each request carries the visitor's country, currency, time zone and VPN and Tor flags. Block or allow countries with an attribute.

Tested in CI on Symfony 7.4 with PHP 8.2 and Symfony 8.2 with PHP 8.5. It needs nothing beyond Symfony components and PHP's curl extension.

## Install

```bash
composer require ipwho/symfony
```

Until the first release, install from GitHub:

```bash
composer config repositories.ipwho-symfony vcs https://github.com/lavrox/ipwho-integration-symfony
composer require ipwho/symfony:dev-main
```

Symfony Flex registers the bundle. Without Flex, add `Ipwho\Symfony\IpwhoSymfonyBundle::class => ['all' => true],` to `config/bundles.php`.

## Set up

Get an API key from the [free plan](https://www.ipwho.org/free-plan) (2,000 lookups a day, no card), and keep it on your server, for example in `.env.local` or your secrets:

```bash
IPWHO_API_KEY=your-key
```

Symfony does not read `.env.local` in tests, so add `IPWHO_API_KEY=test` to `.env.test`, or your tests' requests fail for lack of a key. `WebTestCase` requests come from `127.0.0.1`, which is never sent to IPWho.org. A test that gives a request a public address would call the API.

There is no other config to write. **Every request that reaches your app is now looked up**, before the firewall. Files your web server serves itself are not.

## Use

Ask for an `IpInfo` argument, and put a rule on a controller method or class:

```php
use Ipwho\Symfony\Attribute\AllowCountries;
use Ipwho\Symfony\Attribute\BlockCountries;
use Ipwho\Symfony\IpInfo;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController
{
    #[Route('/')]
    public function index(IpInfo $visitor): JsonResponse
    {
        return new JsonResponse([
            'countryCode' => $visitor->countryCode,
            'currency' => $visitor->currency,
            'timezone' => $visitor->timezone,
            'isVpn' => $visitor->isVpn,
        ]);
    }

    #[Route('/shop')]
    #[BlockCountries(['AQ'])]
    public function shop(): Response
    {
        return new Response('Shop');
    }

    #[Route('/members')]
    #[AllowCountries(['AU', 'NZ'])]
    public function members(): Response
    {
        return new Response('Members');
    }
}
```

Outside a controller, inject `Ipwho\Symfony\Visitor` and call `of($request)`.

## What `IpInfo` holds

For the address `91.0.0.1`:

| Property | Example | |
| --- | --- | --- |
| `ip` | `"91.0.0.1"` | The public address that was looked up. |
| `countryCode` | `"DE"` | Two-letter country code. |
| `country` | `"Germany"` | |
| `isEU` | `true` | Is the country in the EU. |
| `currency` | `"EUR"` | The currency of the country. |
| `timezone` | `"Europe/Berlin"` | IANA time zone name. |
| `isVpn` | `false` | VPN flag. |
| `isTor` | `false` | Tor flag. |
| `data` | `['geoLocation' => …, 'timezone' => …, 'currency' => …, 'security' => …]` | The API's reply, with its own key names (for example `postal_Code`). |
| `error` | `null` | Why there is no answer, if there is none. |

Any property can be `null`. `region` and `city` often are. Location from an IP address is an estimate, and a visitor using a VPN can appear to be in another country. The VPN and Tor flags are basic signals, not a fraud check.

## Block or allow countries

```php
#[BlockCountries(['AQ'])]                          // 403 for these
#[BlockCountries(['AQ'], status: 451)]             // your own status
#[AllowCountries(['AU'], unknown: 'block')]        // only these
```

A rule on a class covers all its actions, and those of classes that extend it. Rules follow the controller, not the URL, so they hold however the route was reached, sub-requests included.

Rules are also checked as soon as the route is matched, before the security firewall, so a rule on your login action covers the login POST the firewall answers. That needs the route to name the controller by its class, as `#[Route]` does. A route with no controller of yours, such as a logout route Symfony generates, takes only the app-wide rules below.

For the whole app, in `config/packages/ipwho.yaml`:

```yaml
ipwho:
    block_countries: ['AQ']
    # allow_countries: ['AU', 'NZ']
```

For your own response, listen for `CountryRefusedEvent`:

```php
use Ipwho\Symfony\Event\CountryRefusedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;

#[AsEventListener]
final class CountryRefusal
{
    public function __invoke(CountryRefusedEvent $event): void
    {
        $status = $event->getResponse()->getStatusCode();
        $event->setResponse(new Response('<h1>Not available here</h1>', $status));
    }
}
```

The visitor is refused whether or not the listener sets a response. A refusal is marked `Cache-Control: private, no-store`. If a CDN, Symfony's HTTP cache or a page cache answers without running your controller, your rules don't run, so don't let one cache the pages you guard.

## When there is no answer

**By default, a visitor whose country is unknown is let through**, by both block and allow rules. This includes the case where your daily lookups have run out. Pass `unknown: 'block'` on a rule (or set `unknown_country: block`) to refuse unknown visitors instead. That also refuses visitors on your own machine or private network, and every new visitor while lookups can't be made.

A country that is already known stays known: if a later lookup for that address fails or is refused, the last answer is used.

A failed lookup never fails the request (an error thrown by your own resolver or skip service is not caught). `$visitor->error` says what happened:

| `error` | Meaning |
| --- | --- |
| `no_public_ip` | The address is private, local or missing. Nothing was sent. |
| `not_found` | The API does not recognise the address. |
| `skipped` | Your skip service returned true. |
| `timeout`, `network_error`, `bad_response`, `http_500`, `runtime_unavailable` and similar | The lookup failed. It is tried again after a minute. When three lookups in a row time out or can't connect, no new lookup starts for 5 seconds, and each further one pauses them again until a lookup is answered; known answers are still used. |
| `invalid_api_key`, `missing_entitlement`, `rate_limit_exceeded`, `burst_limit_exceeded` and other [API refusals](https://www.ipwho.org/docs/gettingstarted/errors) (401, 403, 429) | The API refused. The bundle stops calling for a minute (a second for the burst limit), then tries again. |

Failures are logged as warnings. To report them your way, listen for `Ipwho\Symfony\Event\LookupFailedEvent`. Your key is never in either.

Mistakes in your setup are different. A wrong setting stops the app from building, and a missing key or a bad country code in an attribute is an error on the first request that uses it.

## Behind a proxy

The bundle looks up `$request->getClientIp()`, which follows Symfony's [trusted proxies](https://symfony.com/doc/current/deployment/proxies.html). Behind a proxy or load balancer, name the ones you control:

```yaml
framework:
    trusted_proxies: '10.0.0.1'
    trusted_headers: ['x-forwarded-for', 'x-forwarded-port', 'x-forwarded-proto']
```

Leave one out, and every visitor looks like your proxy: you get no country, or, when the proxy has a public address (Cloudflare, for example), the proxy's country, with no error. Trust too much, and a visitor can choose their own address and get past your rules: `REMOTE_ADDR` trusts whoever connects to your app, so use it only when your app can be reached through your proxy and no other way. With no proxy, leave it unset.

On a host that puts the address in its own header, write a resolver:

```php
use Ipwho\Symfony\IpResolverInterface;
use Symfony\Component\HttpFoundation\Request;

// Only if Cloudflare is in front.
final class CloudflareIp implements IpResolverInterface
{
    public function getIp(Request $request): ?string
    {
        return $request->headers->get('CF-Connecting-IP');
    }
}
```

and set `ipwho.ip_resolver: App\CloudflareIp`. A service implementing `SkipLookupInterface`, set as `ipwho.skip`, says which requests make no lookup.

The guide to [a visitor's real IP address](https://www.ipwho.org/guides/get-visitor-ip-address) covers common hosts.

## Lookups and caching

Each new visitor address uses one lookup (IPv6 addresses in the same /64 share one). The answer is kept for 24 hours in a Symfony cache pool (`cache.app`), and requests that arrive together share one lookup, across PHP processes. An older answer is kept for up to 7 more days, and used only if a new lookup can't be made. Bots have IP addresses too, so count their traffic when you choose a plan.

**The cache pool matters.** PHP forgets everything between requests, so the pool has to be shared: the default filesystem pool, Redis or a database all are; an array pool is not. The shared lookup uses your `framework.lock` store. Servers that don't share a cache each keep their own answers, and clearing the pool starts again. If the cache or the lock store stops working, lookups are still made and a warning is logged.

About `max_entries` addresses are kept, each with one small record used to drop the oldest.

## Options

| `ipwho.` | Default | |
| --- | --- | --- |
| `api_key` | `%env(default::IPWHO_API_KEY)%` | Sent in the `X-API-Key` header, never in the URL. |
| `timeout` | `1.5` | Time limit for a lookup, in seconds. libcurl can go past it while your server's DNS resolver is stuck. |
| `cache_ttl` | `86400` | How long an answer is kept, in seconds. |
| `max_entries` | `10000` | Most addresses kept in the cache. |
| `cache` | `cache.app` | The cache pool. |
| `http_client` | its own client | An `HttpClientInterface` service, for a proxy or your tests. |
| `ip_resolver` | none | Where the visitor's address comes from. Default: `getClientIp()`. |
| `skip` | none | Which requests make no lookup. Country rules then treat the country as unknown. |
| `block_countries` | `[]` | Refused across the whole app. |
| `allow_countries` | not set | If set, only these are let into the app. |
| `unknown_country` | `allow` | What rules do when the country is unknown: `allow` or `block`. |
| `refusal_status` | `403` | The status of a refusal. |

The bundle makes its calls with an HTTP client of its own, so Symfony's profiler does not record the key. If you set `http_client` to a service of yours, anything that records that client's requests can see the `X-API-Key` header.

## Privacy

The bundle sends visitors' IP addresses to IPWho.org, and keeps the answers in your cache. IP addresses can be personal data, so say so in your privacy notice.

## Links

- [IPWho.org](https://www.ipwho.org)
- [Free API key](https://www.ipwho.org/free-plan)
- [API documentation](https://www.ipwho.org/docs)
- [Block or redirect visitors by country in PHP](https://www.ipwho.org/guides/block-countries-php)
- [Source](https://github.com/lavrox/ipwho-integration-symfony)

Built and run by [Lavrox](https://lavrox.com). MIT licence.
