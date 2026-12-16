<?php

declare(strict_types=1);

namespace Rustybar\Laravel;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Container\Container;
use Rustybar\Transport\MemoryStateStore;
use Rustybar\Transport\StateStoreInterface;
use Throwable;

/**
 * Keeps the turn-off state and the rate limits in the Laravel cache, so that
 * all PHP workers stop together. If the cache fails, the state stays in the
 * process.
 */
final class CacheStateStore implements StateStoreInterface
{
    private readonly MemoryStateStore $memory;

    private ?Repository $cache = null;

    private bool $cacheFailed = false;

    public function __construct(private readonly Container $app, private readonly ?string $store = null)
    {
        $this->memory = new MemoryStateStore();
    }

    public function get(string $key): mixed
    {
        $cache = $this->cache();
        if ($cache !== null) {
            try {
                return $cache->get($key);
            } catch (Throwable) {
                $this->cacheFailed = true;
            }
        }

        return $this->memory->get($key);
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->memory->set($key, $value, $ttlSeconds);
        $cache = $this->cache();
        if ($cache !== null) {
            try {
                $cache->put($key, $value, $ttlSeconds);
            } catch (Throwable) {
                $this->cacheFailed = true;
            }
        }
    }

    private function cache(): ?Repository
    {
        if ($this->cacheFailed) {
            return null;
        }
        if ($this->cache !== null) {
            return $this->cache;
        }
        try {
            $this->cache = $this->app->make('cache')->store($this->store);
        } catch (Throwable) {
            $this->cacheFailed = true;
        }

        return $this->cache;
    }
}
