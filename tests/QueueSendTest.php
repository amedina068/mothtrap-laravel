<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Laravel\Tests\Support\CountingCacheStore;
use Mothtrap\Laravel\Tests\Support\ProbeTransport;
use Mothtrap\Transport\TransportInterface;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;

/**
 * The package never sends while the code of a job runs or while the alarm of
 * the job timeout runs. A slow Mothtrap server then cannot fail a job, stop a
 * worker or run a job two times.
 */
#[RequiresPhpExtension('pcntl')]
final class QueueSendTest extends TestCase
{
    use WithConsoleEvents;

    private const FREE = ['running' => 0, 'alarm' => 0, 'jobs' => 0];

    private ProbeTransport $probe;

    private string $calls = '';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->probe = new ProbeTransport(static fn(): array => [
            'running' => ScriptedJob::$running,
            'alarm' => pcntl_alarm(0),
            'jobs' => DB::table('jobs')->count(),
        ]);
        $app->instance(TransportInterface::class, $this->probe);
        $app['config']->set('mothtrap.mode', 'worker');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed.driver', 'null');
    }

    protected function defineDatabaseMigrations(): void
    {
        ScriptedJob::reset();
        Schema::create('jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    protected function defineRoutes($router): void
    {
        Route::get('/sync', static function (): string {
            ScriptedJob::dispatchSync('sync');
            ScriptedJob::$running++;
            Log::warning('after the sync job');
            ScriptedJob::$running--;

            return 'ok';
        });
    }

    private function script(string $name, \Closure $script): void
    {
        ScriptedJob::$scripts[$name] = $script;
    }

    private static function warnings(int $count): void
    {
        for ($n = 1; $n <= $count; $n++) {
            Log::warning('warning ' . $n);
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function work(array $options = ['--stop-when-empty' => true]): void
    {
        $this->artisan('queue:work', $options + ['--timeout' => 60, '--sleep' => 0, '--memory' => 1024])->run();
    }

    /**
     * @return list<string|null>
     */
    private function messages(): array
    {
        return array_map(static fn(array $event): ?string => $event['message']['formatted'] ?? $event['exceptions'][0]['message'] ?? null, $this->probe->events());
    }

    public function test_a_job_with_many_warnings_sends_after_the_queue_removed_it_and_with_no_alarm(): void
    {
        $this->script('noisy', static fn() => self::warnings(120));
        dispatch(new ScriptedJob('noisy'));
        $this->work();

        self::assertSame([self::FREE], $this->probe->moments);
        self::assertCount(120, $this->probe->events());
    }

    public function test_a_job_that_throws_sends_after_the_worker_ended_it(): void
    {
        $this->script('throws', static function (): never {
            self::warnings(60);
            throw new RuntimeException('the job failed');
        });
        dispatch(new ScriptedJob('throws'));
        $this->work();

        self::assertSame([self::FREE], $this->probe->moments);
        $events = $this->probe->events();
        self::assertCount(61, $events);
        self::assertSame('laravel.exception_handler', $events[60]['exceptions'][0]['mechanism']['type']);
        self::assertSame(ScriptedJob::class, $events[60]['contexts']['job']['name']);
    }

    public function test_the_worker_sends_between_two_jobs(): void
    {
        $this->script('one', static fn() => self::warnings(1));
        dispatch(new ScriptedJob('one'));
        dispatch(new ScriptedJob('one'));
        $this->work();

        self::assertSame([array_replace(self::FREE, ['jobs' => 1]), self::FREE], $this->probe->moments);
    }

    public function test_one_job_of_queue_work_once_sends_when_the_command_ends(): void
    {
        $this->script('one', static fn() => self::warnings(60));
        dispatch(new ScriptedJob('one'));
        $this->work(['--once' => true]);

        self::assertSame([self::FREE], $this->probe->moments);
        self::assertCount(60, $this->probe->events());
    }

    public function test_a_sync_job_and_a_command_inside_a_job_do_not_send_and_the_job_data_comes_back(): void
    {
        Artisan::command('scripted:command', function (): void {
            Log::warning('in the command');
        });
        $this->script('inner', static fn() => self::warnings(60));
        $this->script('outer', static function (): void {
            ScriptedJob::dispatchSync('inner');
            Artisan::call('scripted:command');
            Log::warning('the end of the outer job');
        });
        dispatch(new ScriptedJob('outer'));
        $this->work();

        self::assertSame([self::FREE], $this->probe->moments);
        $connections = array_map(static fn(array $event): string => $event['contexts']['job']['connection'], $this->probe->events());
        self::assertSame(['sync' => 60, 'database' => 2], array_count_values($connections));
        self::assertSame('database', $connections[61]);
    }

    public function test_a_sync_job_that_fails_and_that_the_outer_job_catches_leaves_the_outer_data(): void
    {
        $this->script('inner', static fn() => throw new RuntimeException('inner failed'));
        $this->script('outer', static function (): void {
            try {
                ScriptedJob::dispatchSync('inner');
            } catch (RuntimeException) {
            }
        });
        $this->script('next', static fn() => self::warnings(1));
        dispatch(new ScriptedJob('outer'));
        dispatch(new ScriptedJob('next'));
        $this->work();

        self::assertSame(['warning 1'], $this->messages());
        self::assertSame('database', $this->probe->events()[0]['contexts']['job']['connection']);
        $this->client()->captureMessage('after the worker');
        $this->client()->flush();
        self::assertArrayNotHasKey('job', $this->probe->events()[1]['contexts']);
    }

    /**
     * @return array<string, mixed>
     */
    private function eventOf(string $message): array
    {
        foreach ($this->probe->events() as $event) {
            if (in_array($message, [$event['message']['formatted'] ?? null, $event['exceptions'][0]['message'] ?? null], true)) {
                return $event;
            }
        }
        self::fail('No event has the message ' . $message);
    }

    #[DefineEnvironment('requestMode')]
    public function test_only_the_exception_of_a_caught_sync_job_has_the_data_of_the_job(): void
    {
        $this->script('fails', static function (): never {
            Mothtrap::getScope()->setTag('in_job', 'yes');
            Mothtrap::addBreadcrumb('a step of the job');
            throw new RuntimeException('the job');
        });
        Route::get('/caught', static function (): never {
            Mothtrap::addBreadcrumb('a step of the request');
            try {
                ScriptedJob::dispatchSync('fails');
            } catch (RuntimeException $caught) {
            }
            Log::warning('after the job');
            report(new RuntimeException('wrapped', 0, new RuntimeException('middle', 0, $caught)));
            report($caught);
            throw new RuntimeException('the request');
        });
        $this->get('/caught')->assertStatus(500);

        foreach (['after the job', 'the request'] as $message) {
            $event = $this->eventOf($message);
            self::assertSame('GET /caught', $event['transaction']);
            self::assertArrayNotHasKey('job', $event['contexts']);
            self::assertArrayNotHasKey('tags', $event);
            self::assertContains('a step of the request', array_column($event['breadcrumbs'], 'message'));
        }
        foreach (['the job', 'wrapped'] as $message) {
            $event = $this->eventOf($message);
            self::assertSame(ScriptedJob::class, $event['transaction']);
            self::assertSame('sync', $event['contexts']['job']['connection']);
            self::assertSame(['in_job' => 'yes'], $event['tags']);
            self::assertSame(['Processing ' . ScriptedJob::class, 'a step of the job', 'Failed ' . ScriptedJob::class], array_column($event['breadcrumbs'], 'message'));
            self::assertSame('GET', $event['request']['method']);
        }
    }

    public function test_an_event_of_the_failed_method_of_a_sync_job_has_the_data_of_the_job(): void
    {
        $this->script('fails', static fn() => throw new RuntimeException('the job'));
        ScriptedJob::$failed = static fn() => Log::warning('in failed()');
        try {
            ScriptedJob::dispatchSync('fails');
        } catch (RuntimeException) {
        }
        Log::warning('after the job');
        $this->client()->flush();

        self::assertSame(ScriptedJob::class, $this->eventOf('in failed()')['transaction']);
        self::assertArrayNotHasKey('transaction', $this->eventOf('after the job'));
    }

    public function test_a_sync_job_that_fails_or_is_deleted_before_it_throws_ends_too(): void
    {
        $this->script('fails', static function (ScriptedJob $job): never {
            $job->fail(new RuntimeException('failed by hand'));
            throw new RuntimeException('and thrown');
        });
        $this->script('deleted', static function (ScriptedJob $job): never {
            $job->delete();
            throw new RuntimeException('deleted and thrown');
        });
        foreach (['fails', 'deleted'] as $name) {
            try {
                ScriptedJob::dispatchSync($name);
            } catch (RuntimeException) {
            }
            Log::warning('after ' . $name);
        }
        $this->client()->flush();

        foreach (['after fails', 'after deleted'] as $message) {
            self::assertArrayNotHasKey('job', $this->eventOf($message)['contexts']);
        }
    }

    public function test_a_queue_with_no_connection_name_and_a_job_with_a_number_as_its_name_work(): void
    {
        foreach ([null, 5] as $connection) {
            $job = new SyncJob($this->app, (string) json_encode(['displayName' => 7, 'job' => 'x', 'data' => []]), $connection, 'default');
            $this->app['events']->dispatch(new JobProcessing($connection, $job));
            Log::warning('in the job');
            $this->app['events']->dispatch(new JobProcessed($connection, $job));
        }
        $this->client()->flush();
        $events = $this->probe->events();

        self::assertCount(2, $events);
        self::assertSame(['7', '7'], array_column($events, 'transaction'));
        self::assertSame(5, $events[1]['contexts']['job']['connection']);
    }

    public function test_a_long_command_that_catches_the_failure_of_a_sync_job_still_sends(): void
    {
        $this->script('fails', static fn() => throw new RuntimeException('the sync job failed'));
        $sent = 0;
        Artisan::command('scripted:long', function () use (&$sent): void {
            try {
                ScriptedJob::dispatchSync('fails');
            } catch (RuntimeException $error) {
                report($error);
            }
            for ($n = 1; $n <= 120; $n++) {
                Log::warning('warning ' . $n);
            }
            $sent = count(app(TransportInterface::class)->events());
        });
        $this->artisan('scripted:long')->run();

        // The automatic send of the worker mode works: 50 events for each send.
        self::assertSame(100, $sent);
        self::assertCount(121, $this->probe->events());
        self::assertSame(ScriptedJob::class, $this->probe->events()[0]['contexts']['job']['name']);
    }

    public function test_a_sync_job_that_fails_in_a_queue_job_does_not_open_the_send(): void
    {
        $this->script('inner', static fn() => throw new RuntimeException('inner failed'));
        $this->script('outer', static function (): void {
            try {
                ScriptedJob::dispatchSync('inner');
            } catch (RuntimeException) {
            }
            self::warnings(120);
        });
        dispatch(new ScriptedJob('outer'));
        $this->work();

        self::assertSame([self::FREE], $this->probe->moments);
        self::assertCount(120, $this->probe->events());
    }

    public function test_the_worker_sends_the_events_of_a_failed_job_before_the_next_job(): void
    {
        $this->script('throws', static fn() => throw new RuntimeException('the first job failed'));
        $this->script('fails', static fn(ScriptedJob $job) => $job->fail(new RuntimeException('the second job failed')));
        dispatch(new ScriptedJob('throws'));
        dispatch(new ScriptedJob('fails'));
        $this->work();

        // The first send is at the Looping event, with the second job in the queue.
        self::assertSame([array_replace(self::FREE, ['jobs' => 1]), self::FREE], $this->probe->moments);
        self::assertSame(['the first job failed', 'the second job failed'], $this->messages());
    }

    protected function requestMode($app): void
    {
        $this->override($app, ['mothtrap.mode' => 'request']);
    }

    #[DefineEnvironment('requestMode')]
    public function test_a_sync_job_in_a_request_sends_after_the_response(): void
    {
        $this->script('sync', static fn() => self::warnings(60));
        $this->get('/sync')->assertOk();

        self::assertSame([self::FREE], $this->probe->moments);
        $events = $this->probe->events();
        self::assertCount(61, $events);
        self::assertArrayNotHasKey('job', $events[60]['contexts']);
        self::assertSame('GET /sync', $events[60]['transaction']);
    }

    public function test_a_job_that_calls_fail_makes_one_event_with_the_job_data(): void
    {
        $this->script('fails', static fn(ScriptedJob $job) => $job->fail(new RuntimeException('failed by hand')));
        dispatch(new ScriptedJob('fails'));
        $this->work();

        $events = $this->probe->events();
        self::assertCount(1, $events);
        self::assertSame('failed by hand', $events[0]['exceptions'][0]['message']);
        self::assertSame(['type' => 'laravel.queue', 'handled' => false], array_intersect_key($events[0]['exceptions'][0]['mechanism'], ['type' => 1, 'handled' => 1]));
        self::assertSame(ScriptedJob::class, $events[0]['transaction']);
        self::assertSame('database', $events[0]['contexts']['job']['connection']);
        self::assertSame([self::FREE], $this->probe->moments);
    }

    public function test_a_job_that_reports_the_exception_and_calls_fail_makes_one_event(): void
    {
        $this->script('fails', static function (ScriptedJob $job): void {
            $exception = new RuntimeException('reported and failed');
            report($exception);
            $job->fail($exception);
        });
        dispatch(new ScriptedJob('fails'));
        $this->work();

        self::assertSame(['reported and failed'], $this->messages());
    }

    public function test_the_dont_report_list_applies_to_a_job_that_calls_fail(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(\Illuminate\Foundation\Exceptions\Handler::class, $handler);
        $handler->ignore(RuntimeException::class);
        $this->script('fails', static fn(ScriptedJob $job) => $job->fail(new RuntimeException('not for Mothtrap')));
        dispatch(new ScriptedJob('fails'));
        $this->work();

        self::assertSame([], $this->probe->events());
    }

    public function test_a_job_that_times_out_makes_one_event_before_the_worker_ends(): void
    {
        // At a timeout, the worker fires these events in its alarm handler,
        // and then it kills its process.
        $job = new SyncJob($this->app, (string) json_encode(['uuid' => 'x', 'displayName' => ScriptedJob::class, 'job' => 'x', 'data' => []]), 'database', 'default');
        $this->app['events']->dispatch(new JobProcessing('database', $job));
        Log::warning('before the timeout');
        self::assertSame([], $this->probe->moments);
        $this->app['events']->dispatch(new JobFailed('database', $job, new RuntimeException('has timed out')));
        self::assertSame([], $this->probe->moments);
        $this->app['events']->dispatch(new WorkerStopping(1));

        self::assertSame(['before the timeout', 'has timed out'], $this->messages());
        self::assertSame(ScriptedJob::class, $this->probe->events()[1]['contexts']['job']['name']);
    }

    protected function countingStore($app): void
    {
        $this->calls = (string) tempnam(sys_get_temp_dir(), 'mothtrap-calls-');
        $this->override($app, ['cache.stores.counting' => ['driver' => 'counting'], 'mothtrap.cache_store' => 'counting']);
        $file = $this->calls;
        $app->booting(static function () use ($app, $file): void {
            $app['cache']->extend('counting', fn() => $app['cache']->repository(new CountingCacheStore($file)));
        });
    }

    #[DefineEnvironment('countingStore')]
    public function test_a_healthy_job_never_calls_the_cache_store_of_the_app(): void
    {
        $this->script('healthy', static fn() => Log::info('a step'));
        dispatch(new ScriptedJob('healthy'));
        dispatch(new ScriptedJob('healthy'));
        $this->work();
        $healthy = (string) file_get_contents($this->calls);
        $this->script('healthy', static fn() => self::warnings(1));
        dispatch(new ScriptedJob('healthy'));
        $this->work();
        $withEvent = (string) file_get_contents($this->calls);
        unlink($this->calls);

        self::assertSame(['healthy' => 3], ScriptedJob::$runs);
        self::assertSame('', $healthy);
        self::assertNotSame('', $withEvent);
    }

    public function test_an_error_of_the_package_never_fails_a_job(): void
    {
        $this->script('one', static fn() => null);
        // The name of the job comes from the payload. A payload that the
        // package cannot read makes its listener throw.
        $job = new class ($this->app, '{}', 'database', 'default') extends SyncJob {
            public function resolveName(): string
            {
                throw new RuntimeException('no name');
            }
        };
        foreach ([new JobProcessing('database', $job), new JobFailed('database', $job, new RuntimeException('x')), new Looping('database', 'default')] as $event) {
            Event::dispatch($event);
        }
        dispatch(new ScriptedJob('one'));
        $this->work();

        self::assertSame(['one' => 1], ScriptedJob::$runs);
        self::assertSame(0, DB::table('jobs')->count());
        // The gate is open again: the next event goes out.
        Log::warning('still works');
        Event::dispatch(new Looping('database', 'default'));
        self::assertSame(['still works'], $this->messages());
    }
}
