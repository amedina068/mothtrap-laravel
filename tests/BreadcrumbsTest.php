<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Orchestra\Testbench\Attributes\DefineEnvironment;

final class BreadcrumbsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
    }

    protected function queriesOn($app): void
    {
        $app['config']->set('mothtrap.breadcrumbs.queries', true);
    }

    protected function queriesWithBindings($app): void
    {
        $app['config']->set('mothtrap.breadcrumbs.queries', true);
        $app['config']->set('mothtrap.breadcrumbs.query_bindings', true);
    }

    protected function cacheOff($app): void
    {
        $app['config']->set('mothtrap.breadcrumbs.cache', false);
    }

    /**
     * @return list<array<mixed>>
     */
    private function crumbs(): array
    {
        $this->client()->captureMessage('crumbs');

        return $this->onlyEvent()['breadcrumbs'] ?? [];
    }

    public function test_cache_calls_make_breadcrumbs(): void
    {
        Cache::put('cart:7', 'x', 60);
        Cache::get('cart:7');
        Cache::get('cart:8');
        Cache::forget('cart:7');

        self::assertSame(
            ['Cache written: cart:7', 'Cache hit: cart:7', 'Cache missed: cart:8', 'Cache forgotten: cart:7'],
            array_column($this->crumbs(), 'message'),
        );
    }

    public function test_a_cache_key_has_no_session_id_and_no_ip_address(): void
    {
        $session = Str::random(40);
        foreach ([$session, 'laravel_cache_' . $session, 'login:203.0.113.9', 'login|2001:db8::7|web', md5('203.0.113.9') . ':timer', sha1('203.0.113.9'), hash('sha256', '203.0.113.9')] as $key) {
            Cache::get($key);
        }
        foreach (['cart:7', 'page.1.2.3', 'users/12/orders:2026-12-23', 'App\\Models\\VeryLongNameOfAModelWithNoDigitsAtAll', 'at 12:30:45'] as $key) {
            Cache::get($key);
        }

        self::assertSame([
            'Cache missed: [Filtered]',
            'Cache missed: laravel_cache_[Filtered]',
            'Cache missed: login:[Filtered]',
            'Cache missed: login|[Filtered]|web',
            'Cache missed: [Filtered]:timer',
            'Cache missed: [Filtered]',
            'Cache missed: [Filtered]',
            'Cache missed: cart:7',
            'Cache missed: page.1.2.3',
            'Cache missed: users/12/orders:2026-12-23',
            'Cache missed: App\\Models\\VeryLongNameOfAModelWithNoDigitsAtAll',
            'Cache missed: at 12:30:45',
        ], array_column($this->crumbs(), 'message'));
    }

    #[DefineEnvironment('cacheOff')]
    public function test_cache_breadcrumbs_can_be_off(): void
    {
        Cache::put('cart:7', 'x', 60);

        self::assertSame([], $this->crumbs());
    }

    public function test_http_client_calls_make_http_breadcrumbs(): void
    {
        Http::fake(['payments.example/*' => Http::response(['error' => 'declined'], 402)]);
        Http::post('https://payments.example/charges?token=abc', ['amount' => 10]);
        $crumb = $this->crumbs()[0];

        self::assertSame('http', $crumb['type']);
        self::assertSame('http.client', $crumb['category']);
        self::assertSame('warning', $crumb['level']);
        self::assertSame(['method' => 'POST', 'url' => 'https://payments.example/charges?token=[Filtered]', 'status_code' => 402], $crumb['data']);
    }

    public function test_queries_are_off_by_default(): void
    {
        DB::select('select 1 as one');

        self::assertSame([], $this->crumbs());
    }

    #[DefineEnvironment('queriesOn')]
    public function test_queries_can_be_on_with_no_bindings(): void
    {
        DB::select('select ? as one', [1]);
        $crumb = $this->crumbs()[0];

        self::assertSame('query', $crumb['type']);
        self::assertSame('select ? as one', $crumb['message']);
        self::assertArrayNotHasKey('bindings', $crumb['data']);
    }

    #[DefineEnvironment('queriesWithBindings')]
    public function test_query_bindings_are_a_second_option(): void
    {
        DB::select('select ? as one', [1]);

        self::assertSame([1], $this->crumbs()[0]['data']['bindings']);
    }
}
