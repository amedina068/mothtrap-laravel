<?php

declare(strict_types=1);

namespace Mothtrap\Laravel;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Container\Container;
use Mothtrap\Transport\AtomicStateStoreInterface;

/**
 * Keeps the outage pause, the turn-off state and the rate limits in a Laravel
 * cache store, so that several servers of one app can share them. The app
 * must ask for it with mothtrap.cache_store.
 *
 * It is not the default, because PHP cannot stop a cache call that hangs. A
 * Redis server that does not answer costs 60 seconds with the settings of a
 * new Laravel app. When a method throws, the SDK uses the memory of the
 * process.
 */
final class CacheStateStore implements AtomicStateStoreInterface
{
    private ?Repository $cache = null;

    public function __construct(private readonly Container $app, private readonly ?string $store = null) {}

    public function get(string $key): mixed
    {
        return $this->cache()->get($key);
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->cache()->put($key, $value, $ttlSeconds);
    }

    public function add(string $key, mixed $value, int $ttlSeconds): bool
    {
        return $this->cache()->add($key, $value, $ttlSeconds);
    }

    private function cache(): Repository
    {
        return $this->cache ??= $this->app->make('cache')->store($this->store);
    }
}
