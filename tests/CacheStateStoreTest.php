<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mothtrap\Laravel\CacheStateStore;
use Mothtrap\Laravel\Tests\Support\ReferenceServer;
use Mothtrap\Transport\SendState;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;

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
        self::assertNotNull(Cache::get('mothtrap.disabled'));
    }

    public function test_the_servers_of_an_app_share_the_pause_and_one_of_them_sends_the_probe(): void
    {
        $first = new SendState(new CacheStateStore($this->app));
        $second = new SendState(new CacheStateStore($this->app));
        $first->startPause();

        self::assertTrue($second->isPaused());
        self::assertTrue((new CacheStateStore($this->app))->add('mothtrap.probe', 1, 60));
        self::assertFalse((new CacheStateStore($this->app))->add('mothtrap.probe', 1, 60));
    }

    protected function noCache($app): void
    {
        ReferenceServer::reset();
        ReferenceServer::faults([['status' => 503, 'code' => 'cannot_store', 'retryAfter' => 0]]);
        $this->override($app, [
            // Another name of the server, so no other test sees this pause.
            'mothtrap.url' => str_replace('127.0.0.1', 'localhost', ReferenceServer::url()),
            'cache.default' => 'forbidden',
            'cache.stores.forbidden' => ['driver' => 'forbidden'],
        ], true);
    }

    #[DefineEnvironment('noCache')]
    public function test_the_default_state_store_never_calls_the_cache_of_the_app(): void
    {
        $calls = 0;
        Cache::extend('forbidden', function () use (&$calls): never {
            $calls++;
            throw new RuntimeException('The cache of the app hangs.');
        });
        Log::warning('first');
        $this->client()->flush();
        Log::warning('second');
        $this->client()->flush();

        self::assertTrue($this->client()->state()->isPaused());
        self::assertCount(1, ReferenceServer::requests());
        self::assertSame(0, $calls);
    }

    public function test_a_broken_cache_store_keeps_the_state_in_the_process(): void
    {
        $this->app['config']->set('cache.stores.broken', ['driver' => 'does-not-exist']);
        $state = new SendState(new CacheStateStore($this->app, 'broken'));
        $state->disable('key_disabled');

        self::assertSame('key_disabled', $state->disabledReason());
    }
}
