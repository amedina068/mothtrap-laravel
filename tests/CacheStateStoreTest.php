<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Tests;

use Illuminate\Support\Facades\Cache;
use Rustybar\Laravel\CacheStateStore;
use Rustybar\Transport\SendState;

final class CacheStateStoreTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cache.default', 'array');
    }

    public function test_a_turn_off_is_shared_by_all_clients_that_use_the_cache(): void
    {
        $first = new SendState(new CacheStateStore($this->app));
        $second = new SendState(new CacheStateStore($this->app));
        $first->disable('invalid_key');
        $first->block(['event'], 30);

        self::assertSame('invalid_key', $second->disabledReason());
        self::assertTrue($second->isBlocked('event'));
        self::assertSame('invalid_key', Cache::get('rustybar.disabled'));
    }

    public function test_a_broken_cache_store_keeps_the_state_in_the_process(): void
    {
        $this->app['config']->set('cache.stores.broken', ['driver' => 'does-not-exist']);
        $state = new SendState(new CacheStateStore($this->app, 'broken'));
        $state->disable('key_disabled');

        self::assertSame('key_disabled', $state->disabledReason());
    }
}
