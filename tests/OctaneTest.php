<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Laravel\Tests\Support\ProbeTransport;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;

/**
 * Runs the Worker class of Octane with its fake client. The probe counts the
 * responses that the users had at the time of each send.
 */
final class OctaneTest extends TestCase
{
    private ProbeTransport $probe;

    private FakeClient $octane;

    protected function getPackageProviders($app): array
    {
        return [OctaneServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        ScriptedJob::reset();
        $this->octane = new FakeClient([]);
        $this->probe = new ProbeTransport(fn(): int => count($this->octane->responses));
        $app->instance(TransportInterface::class, $this->probe);
        // The console mode of a Swoole or RoadRunner worker.
        $app['config']->set('mothtrap.mode', 'worker');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    protected function defineRoutes($router): void
    {
        Route::get('/warnings/{count}', static function (int $count): string {
            for ($n = 1; $n <= $count; $n++) {
                Log::warning('warning ' . $n);
            }

            return 'ok';
        });
        Route::get('/boom', static fn() => throw new RuntimeException('boom'));
        Route::get('/user', static function (): never {
            app('auth')->guard()->setUser(new GenericUser(['id' => 42]));
            throw new RuntimeException('with a user');
        });
        Route::get('/sync-job', static function (): string {
            ScriptedJob::$scripts['many'] = static function (): void {
                for ($n = 1; $n <= 60; $n++) {
                    Log::warning('in the job');
                }
            };
            ScriptedJob::dispatchSync('many');
            Log::warning('after the job');

            return 'ok';
        });
    }

    private function worker(mixed ...$requests): FakeWorker
    {
        $this->octane->requests = array_values($requests);
        $worker = new FakeWorker(new class ($this->app) extends ApplicationFactory {
            public function __construct(private readonly Application $app)
            {
                parent::__construct('');
            }

            public function createApplication(array $initialInstances = []): Application
            {
                foreach ($initialInstances as $name => $instance) {
                    $this->app->instance($name, $instance);
                }

                return $this->warm($this->app);
            }
        }, $this->octane);
        $worker->boot();

        return $worker;
    }

    public function test_the_package_sends_after_the_user_has_the_response(): void
    {
        $this->worker(Request::create('/warnings/120'), Request::create('/boom'), Request::create('/warnings/60'))->run();

        self::assertSame([1, 2, 3], $this->probe->moments);
        self::assertCount(181, $this->probe->events());
        self::assertSame([], $this->octane->errors);
    }

    public function test_a_sync_job_in_a_request_does_not_send_before_the_response(): void
    {
        $this->worker(Request::create('/sync-job'))->run();

        self::assertSame([1], $this->probe->moments);
        self::assertCount(61, $this->probe->events());
    }

    public function test_the_user_and_the_request_data_do_not_go_into_the_next_request(): void
    {
        $this->worker(Request::create('/user'), Request::create('/boom'))->run();

        [$first, $second] = $this->probe->events();
        self::assertSame(['id' => 42], $first['user']);
        self::assertSame('GET /user', $first['transaction']);
        self::assertArrayNotHasKey('user', $second);
        self::assertSame('GET /boom', $second['transaction']);
    }

    public function test_the_events_of_a_task_wait_for_the_next_tick(): void
    {
        $worker = $this->worker(static function (): string {
            for ($n = 1; $n <= 60; $n++) {
                Log::warning('in the task');
            }

            return 'result';
        });

        self::assertSame('result', $worker->runTasks()[0]->result);
        self::assertSame([], $this->probe->moments, 'A request can still wait for the result of the task.');
        $worker->handleTick();
        self::assertCount(60, $this->probe->events());
    }

    protected function noTicks($app): void
    {
        $this->override($app, ['octane.tick' => false]);
    }

    #[DefineEnvironment('noTicks')]
    public function test_with_no_ticks_a_task_sends_when_it_ends(): void
    {
        $this->worker(static fn() => Log::warning('in the task'))->runTasks();

        self::assertCount(1, $this->probe->events());
    }

    public function test_a_task_that_fails_and_a_worker_that_stops_lose_no_event(): void
    {
        // In the environment "testing", Octane also prints the exception.
        $this->app->instance('env', 'production');
        $worker = $this->worker(static fn() => throw new RuntimeException('the task failed'));
        $worker->runTasks();
        self::assertSame([], $this->probe->moments);
        $worker->terminate();

        self::assertSame('the task failed', $this->probe->events()[0]['exceptions'][0]['message']);
    }
}
