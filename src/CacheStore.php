<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use Closure;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/** A Symfony cache pool, made safe to use while serving a request: nothing here throws. */
class CacheStore
{
    private bool $failed = false;

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly ?LockFactory $locks = null,
        private readonly ?Reporter $reporter = null,
    ) {}

    public function get(string $key): mixed
    {
        return $this->guard(function () use ($key) {
            $item = $this->pool->getItem($key);

            return $item->isHit() ? $item->get() : null;
        }, null);
    }

    public function put(string $key, mixed $value, ?int $seconds): void
    {
        $this->guard(function () use ($key, $value, $seconds): void {
            $item = $this->pool->getItem($key)->set($value)->expiresAfter($seconds);

            if (! $this->pool->save($item)) {
                throw new RuntimeException('not saved');
            }
        }, null);
    }

    public function add(string $key, mixed $value, int $seconds): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }

        $this->put($key, $value, $seconds);

        return true;
    }

    public function forget(string $key): void
    {
        $this->guard(fn () => $this->pool->deleteItem($key), null);
    }

    /** The next number of a counter. A cache pool can't add atomically, so a lock does. */
    public function increment(string $key): int
    {
        $lock = null;

        try {
            $lock = $this->locks?->createLock($key, 5);
            $lock?->acquire(true);
        } catch (Throwable) {
            // Without the lock two requests may get the same number, which is harmless.
        }

        $next = (int) $this->get($key) + 1;
        $this->put($key, $next, null);

        try {
            $lock?->release();
        } catch (Throwable) {
        }

        return $next;
    }

    /**
     * Takes a lock without waiting.
     *
     * @return Closure|null The way to release it, or null if someone else has it.
     *                      With no lock factory it always says yes.
     */
    public function lock(string $name, int $seconds): ?Closure
    {
        $none = static function (): void {};

        return $this->guard(function () use ($name, $seconds, $none) {
            if ($this->locks === null) {
                return $none;
            }

            $lock = $this->locks->createLock($name, $seconds);

            if (! $lock->acquire(false)) {
                return null;
            }

            return function () use ($lock): void {
                $this->guard(fn () => $lock->release(), null);
            };
        }, $none);
    }

    private function guard(Closure $work, mixed $fallback): mixed
    {
        try {
            return $work();
        } catch (Throwable) {
            // The exception is not passed on: it can hold connection details.
            if (! $this->failed) {
                $this->failed = true;
                $this->reporter?->report('cache_error', null, 'ipwho: the cache is not working, so answers are not reused');
            }

            return $fallback;
        }
    }
}
