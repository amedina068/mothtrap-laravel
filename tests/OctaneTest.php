<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TickReceived;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;
use LogicException;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Laravel\Tests\Support\ProbeTransport;
use Mothtrap\Scope;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use RuntimeException;

/**
 * Runs the Worker class of Octane with its fake client. The probe counts the
 * responses that the users had at the time of each send.
 */
final class OctaneTest extends TestCase
{
    use WithConsoleEvents;

    private ProbeTransport $probe;

    private ?RuntimeException $kept = null;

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
        Route::get('/channel', static function (): string {
            Log::getLogger();

            return 'ok';
        });
        Route::get('/context/{id}', static function (string $id): never {
            Context::add('trace_id', $id);
            throw new RuntimeException('boom');
        });
        Route::get('/boom', static fn() => throw new RuntimeException('boom'));
        Route::get('/user', static function (): never {
            app('auth')->guard()->setUser(new GenericUser(['id' => 42]));
            throw new RuntimeException('with a user');
        });
        Route::get('/same-user', static function (): never {
            static $user;
            app('auth')->guard()->setUser($user ??= new GenericUser(['id' => 44]));
            throw new RuntimeException('with the same user object');
        });
        Route::get('/set-user', static function (): never {
            Mothtrap::setUser(['id' => 7, 'email' => 'eva@example.com', 'phone' => '55 1234']);
            throw new RuntimeException('with a user of the app');
        });
        Route::get('/no-user', static function (): never {
            Mothtrap::setUser(null);
            throw new RuntimeException('the app removed the user');
        });
        Route::get('/command', static function (): string {
            Artisan::call('octane:warn');
            Log::warning('after the command');

            return 'ok';
        });
        Route::get('/failed-job', static function (): string {
            ScriptedJob::$scripts['fails'] = static fn() => throw new RuntimeException('the job failed');
            ScriptedJob::dispatchSync('fails');

            return 'ok';
        });
        Route::get('/kept-failure', function (): string {
            app('auth')->guard()->setUser(new GenericUser(['id' => 42]));
            ScriptedJob::$scripts['fails'] = static function (): never {
                Mothtrap::getScope()->setUser(['id' => 42])->setTag('of', 'the first request');
                throw new RuntimeException('the job failed');
            };
            try {
                ScriptedJob::dispatchSync('fails');
            } catch (RuntimeException $error) {
                $this->kept = $error;
            }

            return 'ok';
        });
        Route::get('/circuit-open', fn() => throw new LogicException('circuit open', 0, $this->kept));
        Route::get('/same-failure', fn() => throw $this->kept);
        Route::get('/job-in-scope', static function (): string {
            ScriptedJob::$scripts['warns'] = static fn() => Log::warning('in the job');
            Mothtrap::withScope(static function (Scope $scope): void {
                $scope->setTag('part', 'import');
                ScriptedJob::dispatchSync('warns');
                Log::warning('after the job');
            });

            return 'ok';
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

    /**
     * The server scripts of Octane do this after each request, task and tick.
     * The oldest versions of Octane do not have the event.
     */
    private function release(FakeWorker $worker): void
    {
        if (method_exists($worker, 'operationReleased')) {
            $worker->operationReleased();
        } else {
            $this->app['events']->dispatch('Laravel\Octane\Events\OperationReleased');
        }
    }

    public function test_the_package_sends_after_the_user_has_the_response(): void
    {
        $this->worker(Request::create('/warnings/120'), Request::create('/boom'), Request::create('/warnings/60'))->run();

        self::assertSame([1, 2, 3], $this->probe->moments);
        self::assertCount(181, $this->probe->events());
        self::assertSame([], $this->octane->errors);
    }

    public function test_the_log_channel_works_after_a_request_with_no_log_line(): void
    {
        // Octane removes the container of the first request, and keeps the log
        // channel that this request made.
        $this->worker(Request::create('/channel'), Request::create('/warnings/2'), Request::create('/warnings/2'))->run();

        self::assertCount(4, $this->probe->events());
    }

    protected function tags($app): void
    {
        $this->override($app, ['mothtrap.tags' => ['region' => 'mx']]);
    }

    #[DefineEnvironment('tags')]
    public function test_each_request_has_its_own_data_of_the_context_facade_and_the_tags_stay(): void
    {
        $this->worker(Request::create('/context/one'), Request::create('/context/two'), Request::create('/warnings/1'))->run();
        [$one, $two, $none] = $this->probe->events();

        self::assertSame(['trace_id' => 'one'], $one['contexts']['laravel']);
        self::assertSame(['trace_id' => 'two'], $two['contexts']['laravel']);
        self::assertArrayNotHasKey('laravel', $none['contexts']);
        self::assertSame([['region' => 'mx'], ['region' => 'mx'], ['region' => 'mx']], [$one['tags'], $two['tags'], $none['tags']]);
    }

    public function test_a_sync_job_in_a_request_does_not_send_before_the_response(): void
    {
        $this->worker(Request::create('/sync-job'))->run();

        self::assertSame([1], $this->probe->moments);
        self::assertCount(61, $this->probe->events());
    }

    public function test_a_command_in_a_request_does_not_send_before_the_response(): void
    {
        Artisan::command('octane:warn', function (): void {
            Log::warning('in the command');
        });
        // The console mode of the test. In a real worker, runningInConsole()
        // is false. The package must wait in both cases.
        self::assertTrue($this->app->runningInConsole());
        $this->worker(Request::create('/command'))->run();

        self::assertSame([1], $this->probe->moments);
        self::assertCount(2, $this->probe->events());
        self::assertSame('octane:warn', $this->probe->events()[0]['contexts']['command']['name']);
    }

    public function test_a_failed_sync_job_does_not_change_the_scope_of_the_next_request(): void
    {
        $this->worker(Request::create('/failed-job'), Request::create('/job-in-scope'))->run();

        [$failed, $job, $after] = $this->probe->events();
        self::assertSame(ScriptedJob::class, $failed['contexts']['job']['name']);
        self::assertSame(['part' => 'import'], $job['tags']);
        self::assertSame(['part' => 'import'], $after['tags']);
        self::assertArrayNotHasKey('job', $after['contexts']);
    }

    public function test_an_exception_that_the_app_keeps_gives_no_data_to_the_next_request(): void
    {
        $this->worker(Request::create('/kept-failure'), Request::create('/circuit-open'), Request::create('/same-failure'))->run();
        $events = $this->probe->events();

        self::assertSame(['LogicException', 'RuntimeException'], array_column($events[0]['exceptions'], 'type'));
        self::assertSame(['GET /circuit-open', 'GET /same-failure'], array_column($events, 'transaction'));
        foreach ($events as $event) {
            self::assertSame(['ip_address' => '127.0.0.1'], $event['user']);
            self::assertArrayNotHasKey('tags', $event);
            self::assertArrayNotHasKey('job', $event['contexts']);
            self::assertStringNotContainsString('ScriptedJob', implode(' ', array_column($event['breadcrumbs'] ?? [], 'message')));
        }
    }

    public function test_an_exception_that_a_late_listener_reports_still_has_the_data_of_its_job(): void
    {
        $worker = $this->worker(Request::create('/kept-failure'));
        $this->app['events']->listen(RequestTerminated::class, fn() => report($this->kept));
        $worker->run();
        $this->release($worker);
        $events = $this->probe->events();

        self::assertCount(1, $events);
        self::assertSame(ScriptedJob::class, $events[0]['transaction']);
        self::assertSame(['of' => 'the first request'], $events[0]['tags']);
    }

    public function test_an_event_of_a_late_listener_goes_out_when_octane_released_the_request(): void
    {
        $worker = $this->worker(Request::create('/warnings/1'));
        $this->app['events']->listen(RequestTerminated::class, static function (): void {
            Log::warning('after the request');
        });
        $worker->run();
        $this->release($worker);

        self::assertCount(2, $this->probe->events());
    }

    public function test_the_user_and_the_request_data_do_not_go_into_the_next_request(): void
    {
        $this->worker(Request::create('/user'), Request::create('/boom'))->run();

        [$first, $second] = $this->probe->events();
        self::assertSame(['id' => '42', 'ip_address' => '127.0.0.1'], $first['user']);
        self::assertSame('GET /user', $first['transaction']);
        self::assertSame(['ip_address' => '127.0.0.1'], $second['user']);
        self::assertSame('GET /boom', $second['transaction']);
    }

    public function test_one_user_object_can_be_in_more_than_one_request(): void
    {
        $same = Request::create('/same-user');
        $this->worker($same, Request::create('/boom'), $same, Request::create('/boom'))->run();

        $guest = ['ip_address' => '127.0.0.1'];
        $user = ['id' => '44'] + $guest;
        self::assertSame([$user, $guest, $user, $guest], array_map(static fn(array $event): ?array => $event['user'] ?? null, $this->probe->events()));
    }

    public function test_the_user_that_the_app_gives_does_not_go_into_the_next_request(): void
    {
        $this->worker(Request::create('/set-user'), Request::create('/boom'), Request::create('/no-user'), Request::create('/user'))->run();
        [$given, $none, $removed, $found] = $this->probe->events();

        self::assertSame(['id' => '7', 'email' => 'eva@example.com', 'ip_address' => '127.0.0.1', 'data' => ['phone' => '55 1234']], $given['user']);
        self::assertSame(['ip_address' => '127.0.0.1'], $none['user']);
        self::assertArrayNotHasKey('user', $removed);
        self::assertSame(['id' => '42', 'ip_address' => '127.0.0.1'], $found['user']);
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
        // bin/swoole-server gives the result to the request after this event.
        $this->release($worker);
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
        $this->release($worker);
        self::assertSame([], $this->probe->moments);
        $worker->terminate();

        self::assertSame('the task failed', $this->probe->events()[0]['exceptions'][0]['message']);
    }

    private function requestFrom(string $address, string $path = '/warnings/1'): Request
    {
        return Request::create($path, server: ['REMOTE_ADDR' => $address]);
    }

    public function test_each_request_has_its_own_address(): void
    {
        $this->worker(
            $this->requestFrom('203.0.113.1'),
            $this->requestFrom('203.0.113.2'),
            $this->requestFrom('203.0.113.3', '/no-user'),
            $this->requestFrom('', '/warnings/1'),
            $this->requestFrom('203.0.113.5', '/user'),
        )->run();
        $users = array_map(static fn(array $event): ?array => $event['user'] ?? null, $this->probe->events());

        self::assertSame([
            ['ip_address' => '203.0.113.1'],
            ['ip_address' => '203.0.113.2'],
            null,
            null,
            ['id' => '42', 'ip_address' => '203.0.113.5'],
        ], $users);
    }

    /**
     * The mode of a real worker: bin/bootstrap.php of Octane turns the console
     * mode off, so the package cannot see that a task has no request.
     */
    private function leaveConsole(): void
    {
        (function (): void {
            $this->isRunningInConsole = false;
        })->call($this->app);
    }

    public function test_work_after_a_request_never_has_the_address_of_the_request(): void
    {
        $this->leaveConsole();
        $worker = $this->worker($this->requestFrom('203.0.113.1'));
        $worker->run();
        $this->release($worker);
        $this->client()->captureMessage('between two requests');
        $this->app['events']->listen(TickReceived::class, static fn() => Log::warning('in the tick'));
        $worker->handleTick();
        $worker->handleTask(static fn() => Log::warning('in the task'));
        $worker->terminate();
        $events = $this->probe->events();

        self::assertSame(['warning 1', 'between two requests', 'in the tick', 'in the task'], array_map(static fn(array $event): string => $event['message']['formatted'], $events));
        self::assertSame(['ip_address' => '203.0.113.1'], $events[0]['user']);
        foreach (array_slice($events, 1) as $event) {
            self::assertArrayNotHasKey('user', $event);
            self::assertArrayNotHasKey('request', $event);
        }
        self::assertSame([], array_filter(array_column(array_slice($events, 2), 'transaction')));
    }

    protected function octaneProcess($app): void
    {
        $_SERVER['LARAVEL_OCTANE'] = '1';
    }

    #[DefineEnvironment('octaneProcess')]
    public function test_the_start_of_a_worker_has_no_address(): void
    {
        unset($_SERVER['LARAVEL_OCTANE']);
        $this->leaveConsole();
        $this->client()->captureMessage('at the start');
        $this->worker($this->requestFrom('203.0.113.1'))->run();
        [$start, $request] = $this->probe->events();

        self::assertArrayNotHasKey('user', $start);
        self::assertArrayNotHasKey('request', $start);
        self::assertSame(['ip_address' => '203.0.113.1'], $request['user']);
    }
}
