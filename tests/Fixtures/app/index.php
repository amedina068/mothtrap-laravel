<?php

declare(strict_types=1);

// A small Laravel app for the tests that need a real process: PHP-FPM or the
// command line. The test gives the URL of the server in MOTHTRAP_URL. With
// STORE_CALLS, the package gets a cache store that writes its calls there.

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Laravel\Tests\Support\CountingCacheStore;
use Orchestra\Testbench\Foundation\Application as Testbench;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__ . '/../../../vendor/autoload.php';

$app = Testbench::create(
    resolvingCallback: static function ($app): void {
        $app->booting(static function () use ($app): void {
            $app['config']->set('app.debug', false);
            $app['config']->set('mothtrap.url', $_SERVER['MOTHTRAP_URL']);
            $app['config']->set('mothtrap.key', 'mts_0123456789abcdef0123456789abcdef');
            $app['config']->set('queue.default', 'sync');
            $file = $_SERVER['STORE_CALLS'] ?? null;
            if (is_string($file)) {
                $app['config']->set('cache.stores.counting', ['driver' => 'counting']);
                $app['config']->set('mothtrap.cache_store', 'counting');
                Cache::extend('counting', fn() => Cache::repository(new CountingCacheStore($file)));
            }
            $app['config']->set('logging.default', 'mothtrap');
            $app['config']->set('logging.channels.mothtrap', ['driver' => 'mothtrap', 'level' => 'warning']);
        });
    },
    options: ['extra' => ['providers' => [\Mothtrap\Laravel\MothtrapServiceProvider::class]]],
);

$warn = static function (): string {
    Log::warning('Stock is low');

    return 'page';
};
$healthy = static function (): string {
    // A breadcrumb, and a job that makes no event.
    Log::info('A step');
    ScriptedJob::$scripts['healthy'] = static fn() => Log::info('A step of the job');
    ScriptedJob::dispatch('healthy');

    return 'page';
};
Route::get('/ok', $healthy);
Route::get('/warn', $warn);
Route::get('/exit', static function () use ($warn): never {
    exit($warn());
});
Route::get('/dd', static function () use ($warn): never {
    dd($warn());
});
Route::get('/artisan', static function () use ($warn): string {
    Artisan::call('app:warn');

    return $warn();
});
Artisan::command('app:warn', function () use ($warn): void {
    foreach (range(1, 3) as $n) {
        $warn();
    }
});

Artisan::command('app:ok', function () use ($healthy): void {
    $healthy();
});

if (PHP_SAPI === 'cli') {
    exit($app->make(ConsoleKernel::class)->handle(new ArgvInput(), new ConsoleOutput()));
}
$kernel = $app->make(HttpKernel::class);
$request = Request::capture();
$response = $kernel->handle($request)->send();
$kernel->terminate($request, $response);
