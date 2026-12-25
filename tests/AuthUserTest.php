<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Tests\Fixtures\ActsAs;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The logged-in user of a process that does more than one piece of work. The
 * guard of Laravel keeps the user after the work ends. The user of another
 * person must not be in an event, and a user that the app sets again must be
 * there.
 */
final class AuthUserTest extends TestCase
{
    use WithConsoleEvents;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        ScriptedJob::reset();
        ActsAs::$user = null;
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed.driver', 'null');
    }

    protected function defineDatabaseMigrations(): void
    {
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

    private static function user(int $id): GenericUser
    {
        return new GenericUser(['id' => $id]);
    }

    /**
     * The app logs in the user of the Context, as in the documentation of Laravel.
     */
    private static function hydrate(): void
    {
        Context::hydrated(static function (Repository $context): void {
            if ($context->hasHidden('auth_id')) {
                auth()->setUser(self::user($context->getHidden('auth_id')));
            }
        });
    }

    /**
     * Puts a job in the queue for each script. A number is a job that only logs,
     * and the Context of the job has this number as the id of the user.
     *
     * @param  list<int|Closure(ScriptedJob): void|null>  $jobs
     * @param  list<object>  $middleware
     */
    private static function dispatchAll(array $jobs, array $middleware = []): void
    {
        foreach ($jobs as $index => $job) {
            ScriptedJob::$scripts["job {$index}"] = $job instanceof Closure ? $job : static fn() => Log::warning('in the job');
            is_int($job) ? Context::addHidden('auth_id', $job) : Context::forgetHidden('auth_id');
            dispatch((new ScriptedJob("job {$index}"))->through($middleware));
        }
        Context::flush();
    }

    /**
     * @param  list<int|Closure(ScriptedJob): void|null>  $jobs
     * @param  list<object>  $middleware
     */
    private static function work(array $jobs, array $middleware = [], string $runner = 'worker'): void
    {
        self::dispatchAll($jobs, $middleware);
        if ($runner === 'worker') {
            app(\Illuminate\Contracts\Console\Kernel::class)->call('queue:work', ['--stop-when-empty' => true, '--memory' => 1024, '--sleep' => 0]);

            return;
        }
        foreach ($jobs as $_) {
            if ($runner === 'once') {
                // It does not fire the Looping event.
                app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(maxTries: 1));
            } else {
                // A runner of a serverless platform does not fire JobPopping.
                $job = app('queue')->connection('database')->pop('default');
                self::assertNotNull($job);
                try {
                    app('queue.worker')->process('database', $job, new WorkerOptions(maxTries: 1));
                } catch (RuntimeException $error) {
                    report($error);
                }
            }
        }
    }

    /**
     * Who sets the user, when the work ends, and the id of the user in each
     * event. An event is one log line.
     *
     * @return iterable<string, array{Closure(): void, list<int|null>}>
     */
    public static function work_and_users(): iterable
    {
        $log = static fn() => Log::warning('x');
        $login = static fn(int $id): Closure => static function () use ($id): void {
            auth()->setUser(self::user($id));
            Log::warning('x');
        };
        $worker = static fn(Closure $start, array $jobs, string $runner = 'worker'): Closure => static function () use ($start, $jobs, $runner): void {
            self::hydrate();
            $start();
            self::work($jobs, runner: $runner);
        };
        $none = static function (): void {};
        $startUser = static fn() => auth()->setUser(self::user(9));

        yield 'the worker start | the job ends' => [$worker($startUser, [$log, $log, $log]), [9, 9, 9]];
        yield 'the worker start, then a job | the job ends' => [$worker($startUser, [$log, $login(1), $log]), [9, 1, null]];
        foreach (['worker', 'once', 'no popping'] as $runner) {
            yield "the Context | the job ends | {$runner}" => [$worker($none, [1, null, null], $runner), [1, null, null]];
            yield "the Context of each job | the job ends | {$runner}" => [$worker($none, [1, 2, null, 1], $runner), [1, 2, null, 1]];
            yield "the worker start, then the Context | the job ends | {$runner}" => [$worker($startUser, [null, 1, null], $runner), [9, 1, null]];
            yield "the job | the job ends | {$runner}" => [$worker($none, [$login(1), $log, $login(2), $log], $runner), [1, null, 2, null]];
            yield "the job | the job throws | {$runner}" => [$worker($none, [static function (): never {
                auth()->setUser(self::user(1));
                throw new RuntimeException('x');
            }, $log], $runner), [1, null]];
        }
        yield 'the job | the job calls fail()' => [$worker($none, [static function (ScriptedJob $job): void {
            auth()->setUser(self::user(1));
            $job->fail(new RuntimeException('x'));
        }, $log]), [1, null]];
        yield 'the job | the job goes back to the queue' => [$worker($none, [static function (ScriptedJob $job) use ($log): void {
            auth()->setUser(self::user(1));
            $log();
            $job->release(600);
        }, $log]), [1, null]];

        foreach (['worker', 'no popping'] as $runner) {
            yield "the job, with a sync job in it | the job ends | {$runner}" => [$worker($none, [static function () use ($login, $log): void {
                $login(1)();
                ScriptedJob::$scripts['inner'] = $log;
                ScriptedJob::dispatchSync('inner');
            }, $log, $login(1), $log], $runner), [1, 1, null, 1, null]];
        }

        $same = static function () use ($log): void {
            static $bot;
            auth()->setUser($bot ??= self::user(2));
            $log();
        };
        yield 'one object in each job | the job ends' => [$worker($none, [$same, $same, $log, $same, $log]), [2, 2, null, 2, null]];
        yield 'one object in the middleware of each job | the job ends' => [static function () use ($log): void {
            ActsAs::$user = self::user(3);
            self::work([$log, $log, static function () use ($log): void {
                $log();
                ActsAs::$user = null;
            }, $log], [new ActsAs()]);
        }, [3, 3, 3, null]];
        yield 'the job | reset() in the job' => [$worker($none, [static function () use ($log, $login): void {
            $login(1)();
            Mothtrap::reset();
            $log();
            $login(2)();
            Mothtrap::reset();
            $log();
        }, $log]), [1, 1, 2, null, null]];
        yield 'the worker start | reset() in the job' => [$worker($startUser, [static function () use ($log): void {
            Mothtrap::reset();
            $log();
            Mothtrap::reset();
            $log();
        }, $log]), [9, 9, 9]];

        $messages = static fn(Closure $start, array $handlers): Closure => static function () use ($start, $handlers): void {
            $start();
            foreach ($handlers as $handler) {
                Mothtrap::reset();
                $handler();
            }
        };
        yield 'the daemon start | reset()' => [$messages($startUser, [$log, $log, $log]), [9, 9, 9]];
        yield 'the daemon start, then a message | reset()' => [$messages($startUser, [$log, $login(1), $log]), [9, 1, null]];
        yield 'the message | reset()' => [$messages($none, [$login(1), $log, $login(2), $log]), [1, null, 2, null]];
        yield 'one object in each message | reset()' => [$messages($none, [$same, $same, $log, $same, $log]), [2, 2, null, 2, null]];
        $service = self::user(9);
        yield 'the daemon start, and the same object after a message | reset()' => [$messages(static fn() => auth()->setUser($service), [$login(1), static function () use ($service, $log): void {
            auth()->setUser($service);
            $log();
        }, $log]), [1, 9, 9]];

        yield 'the task | the task ends' => [static function () use ($log, $same): void {
            foreach ([$same, $log, $same, $log] as $index => $task) {
                app(Schedule::class)->call($task)->name("task {$index}")->everyMinute();
            }
            app(\Illuminate\Contracts\Console\Kernel::class)->call('schedule:run');
        }, [2, null, 2, null]];
    }

    /**
     * @param  Closure(): void  $run
     * @param  list<int|null>  $expected
     */
    #[DataProvider('work_and_users')]
    public function test_the_logged_in_user_of_each_event(Closure $run, array $expected): void
    {
        $run();

        self::assertSame($expected, $this->ids());
    }

    public function test_reset_in_a_web_request_keeps_the_logged_in_user(): void
    {
        Route::get('/reset', static function (): string {
            foreach ([1, 2] as $id) {
                Mothtrap::reset();
                auth()->setUser($user = self::user($id));
                Mothtrap::reset();
                Log::warning('after reset()');
                auth()->setUser($user);
                Log::warning('with the same object');
            }

            return 'ok';
        });
        // Testbench runs a request in the console mode.
        (function (): void {
            $this->isRunningInConsole = false;
        })->call($this->app);
        $this->get('/reset')->assertOk();

        self::assertSame([1, 1, 2, 2], $this->ids());
    }

    /**
     * @return list<int|null>
     */
    private function ids(): array
    {
        return array_map(static fn(array $event): ?int => isset($event['user']) ? (int) $event['user']['id'] : null, $this->sentEvents());
    }
}
