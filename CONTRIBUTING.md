# Contributing to ipwho/symfony

Notes for maintainers. To use the package, see the [README](README.md).

## Development

```bash
composer install
vendor/bin/phpunit      # a real Symfony kernel against a stand-in API
```

CI (`.github/workflows/ci.yml`) runs the tests on PHP 8.2 with Symfony 7.4 and PHP 8.5 with Symfony 8.2, runs `example/index.php`, then installs the bundle into a new Symfony app. It has no API key and makes no calls to api.ipwho.org.

`tests/reply-91.0.0.1.json` is a reply captured from the live API.

## Publishing to Packagist

The repository has to be public. Submit its URL once at packagist.org, then tag a release on `main` (`git tag v0.1.0 && git push origin v0.1.0`). Keep `LookupClient::VERSION` (sent in the `User-Agent`) in step with the tag. Before the first release, delete the "Until the first release" block from the README.

## Layout

`src/LookupClient.php` (cache, pauses, the call) · `src/Visitor.php` (one answer per request) · `src/EventListener/` (lookup and rules) · `src/Attribute/` · `src/IpwhoSymfonyBundle.php` (config) · `tests/` · `example/index.php`.
