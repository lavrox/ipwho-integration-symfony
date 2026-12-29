<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;

/** A cache whose server is down. */
final class BrokenPool implements CacheItemPoolInterface
{
    public function getItem(string $key): CacheItemInterface
    {
        throw new RuntimeException('cache down');
    }

    public function getItems(array $keys = []): iterable
    {
        throw new RuntimeException('cache down');
    }

    public function hasItem(string $key): bool
    {
        throw new RuntimeException('cache down');
    }

    public function clear(): bool
    {
        throw new RuntimeException('cache down');
    }

    public function deleteItem(string $key): bool
    {
        throw new RuntimeException('cache down');
    }

    public function deleteItems(array $keys): bool
    {
        throw new RuntimeException('cache down');
    }

    public function save(CacheItemInterface $item): bool
    {
        throw new RuntimeException('cache down');
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        throw new RuntimeException('cache down');
    }

    public function commit(): bool
    {
        throw new RuntimeException('cache down');
    }
}
