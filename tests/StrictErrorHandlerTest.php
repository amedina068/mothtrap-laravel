<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use ErrorException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Laravel\Tests\Support\ReferenceServer;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;

/**
 * An error handler of the app that throws for each warning, also for a call
 * with "@". No warning of the package or of the SDK reaches it, and the
 * outage pause works.
 */
final class StrictErrorHandlerTest extends TestCase
{
    private const SOURCES = ['/src/', '/config/', '/compat/'];

    /** @var list<string> */
    private array $warnings = [];

    protected function defineEnvironment($app): void
    {
        $this->watchWarnings();
        parent::defineEnvironment($app);
        ScriptedJob::reset();
        ScriptedJob::$scripts['warn'] = static fn() => Log::warning('in the job');
        $app['config']->set('queue.default', 'sync');
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        parent::tearDown();
    }

    protected function defineRoutes($router): void
    {
        Route::get('/ok', static function (): string {
            Log::info('a step');

            return 'ok';
        });
        Route::get('/boom', static fn() => throw new RuntimeException('boom'));
        Route::get('/job', static function (): string {
            ScriptedJob::dispatch('warn');

            return 'ok';
        });
    }

    private function watchWarnings(): void
    {
        $previous = set_error_handler(function (int $type, string $message, string $file, int $line) use (&$previous): bool {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                $path = str_replace([dirname(__DIR__), (string) realpath(dirname(__DIR__) . '/vendor/mothtrap/mothtrap-php')], '', $frame['file'] ?? '');
                foreach (self::SOURCES as $source) {
                    if (str_starts_with($path, $source)) {
                        $this->warnings[] = $message;
                        throw new ErrorException($message, 0, $type, $file, $line);
                    }
                }
            }

            return is_callable($previous) ? (bool) $previous($type, $message, $file, $line) : false;
        });
    }

    protected function failingServer($app): void
    {
        ReferenceServer::reset();
        ReferenceServer::faults([['status' => 503, 'code' => 'cannot_store', 'retryAfter' => 0]]);
        // Another name of the server, so no other test sees this pause.
        $this->override($app, ['mothtrap.url' => str_replace('127.0.0.1', 'LOCALHOST', ReferenceServer::url()), 'mothtrap.release' => (require __DIR__ . '/../config/mothtrap.php')['release']], true);
    }

    #[DefineEnvironment('failingServer')]
    public function test_no_warning_reaches_the_app_and_the_pause_works(): void
    {
        $this->get('/ok')->assertOk();
        self::assertCount(0, ReferenceServer::requests());
        $this->get('/boom')->assertStatus(500);
        $this->get('/job')->assertOk();
        Artisan::call('about');

        self::assertSame([], $this->warnings);
        self::assertCount(1, ReferenceServer::requests());
        self::assertTrue($this->client()->state()->isPaused());
        $this->client()->state()->endPause();
        $this->get('/job')->assertOk();
        self::assertSame([], $this->warnings);
        self::assertCount(2, ReferenceServer::requests());
    }
}
