<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Exception;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use LogicException;
use Mothtrap\Laravel\Facades\Mothtrap;
use Mothtrap\Laravel\Tests\Fixtures\ScriptedJob;
use Mothtrap\Laravel\Tests\Fixtures\SilentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class ConsoleTest extends TestCase
{
    use WithConsoleEvents;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cache.default', 'array');
        $app->booted(static function (): void {
            Artisan::command('contract:fail', function (): never {
                throw new RuntimeException('The command failed');
            });
            Artisan::command('contract:pass', function (): int {
                Mothtrap::captureMessage('From a passing command');

                return 0;
            });
        });
    }

    public function test_a_failed_command_has_the_command_context(): void
    {
        // The console kernel of the app reports the exception to the handler.
        // The kernel of Testbench throws it, so the test reports it.
        try {
            Artisan::call('contract:fail');
            self::fail('The command did not throw.');
        } catch (RuntimeException $error) {
            $this->app->make(ExceptionHandler::class)->report($error);
        }
        $event = $this->onlyEvent();

        self::assertSame('contract:fail', $event['transaction']);
        self::assertSame('contract:fail', $event['contexts']['command']['name']);
        self::assertSame('The command failed', $event['exceptions'][0]['message']);
        self::assertArrayNotHasKey('request', $event);
    }

    public function test_a_command_inside_a_command_does_not_send(): void
    {
        Artisan::command('contract:outer', function (): int {
            Mothtrap::captureMessage('Before the inner command');
            Artisan::call('contract:pass');
            $this->line((string) count(app(\Mothtrap\Transport\TransportInterface::class)->batches));

            return 0;
        });
        $this->artisan('contract:outer')->expectsOutput('0')->assertExitCode(0)->run();

        self::assertCount(1, $this->transport->batches);
        self::assertCount(2, $this->transport->events());
    }

    public function test_a_finished_command_sends_its_events(): void
    {
        Artisan::call('contract:pass');

        $events = $this->transport->events();
        self::assertCount(1, $events);
        self::assertSame('contract:pass', $events[0]['contexts']['command']['name']);
    }

    public function test_a_failed_scheduled_task_is_sent(): void
    {
        $task = new Event($this->app->make(CacheEventMutex::class), 'php artisan comics:import');
        $task->cron('0 3 * * *');
        $this->failTask($task, new RuntimeException('Import failed'));
        $this->client()->captureMessage('after the task');
        [$event, $next] = $this->sentEvents();

        self::assertSame(['type' => 'laravel.schedule', 'handled' => false], $event['exceptions'][0]['mechanism']);
        self::assertSame('0 3 * * *', $event['contexts']['schedule']['expression']);
        self::assertStringContainsString('comics:import', $event['transaction']);
        self::assertArrayNotHasKey('schedule', $next['contexts']);
        self::assertArrayNotHasKey('transaction', $next);
    }

    /**
     * What ScheduleRunCommand does with the exception of a task.
     */
    private function failTask(Event $task, \Throwable $error): void
    {
        $this->app['events']->dispatch(new ScheduledTaskFailed($task, $error));
        $this->app->make(ExceptionHandler::class)->report($error);
    }

    private function handler(): Handler
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(Handler::class, $handler);

        return $handler;
    }

    public function test_schedule_run_sends_the_failure_of_a_task_one_time(): void
    {
        $this->app->make(Schedule::class)->call(static fn() => throw new RuntimeException('Import failed'))->name('import')->everyMinute();
        $this->artisan('schedule:run')->run();
        $event = $this->onlyEvent();

        self::assertSame('Import failed', $event['exceptions'][0]['message']);
        self::assertSame('laravel.schedule', $event['exceptions'][0]['mechanism']['type']);
        self::assertSame('import', $event['contexts']['schedule']['description']);
    }

    public function test_the_failure_of_a_sync_job_in_a_task_has_the_job_and_the_task(): void
    {
        ScriptedJob::$scripts['fails'] = static fn() => throw new RuntimeException('the job');
        $this->app->make(Schedule::class)->call(static fn() => ScriptedJob::dispatchSync('fails'))->name('import')->everyMinute();
        $this->artisan('schedule:run')->run();
        ScriptedJob::reset();
        $event = $this->onlyEvent();

        self::assertSame('import', $event['contexts']['schedule']['description']);
        self::assertSame(ScriptedJob::class, $event['contexts']['job']['name']);
    }

    public function test_a_task_that_wraps_the_exception_of_an_earlier_task_has_no_data_of_that_task(): void
    {
        $kept = null;
        ScriptedJob::$scripts['fails'] = static function (): never {
            Mothtrap::getScope()->setUser(['id' => 42]);
            throw new RuntimeException('the first task');
        };
        $schedule = $this->app->make(Schedule::class);
        $schedule->call(static function () use (&$kept): void {
            try {
                ScriptedJob::dispatchSync('fails');
            } catch (RuntimeException $caught) {
                $kept = $caught;
                throw $caught;
            }
        })->name('first')->everyMinute();
        $schedule->call(static function () use (&$kept): void {
            report(new LogicException('the second task', 0, $kept));
        })->name('second')->everyMinute();
        $this->artisan('schedule:run')->run();
        ScriptedJob::reset();
        [$first, $second] = $this->sentEvents();

        self::assertSame('first', $first['contexts']['schedule']['description']);
        self::assertSame(['id' => '42'], $first['user']);
        self::assertSame('schedule:run', $second['transaction']);
        self::assertArrayNotHasKey('schedule', $second['contexts']);
        self::assertArrayNotHasKey('job', $second['contexts']);
        self::assertArrayNotHasKey('user', $second);
        self::assertCount(2, $second['exceptions']);
    }

    public function test_the_user_of_a_scheduled_task_is_not_in_the_next_task(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $schedule->call(static function (): never {
            Mothtrap::getScope()->setUser(['id' => 42, 'email' => 'ana@example.com'])->setTag('of', 'the first task');
            throw new RuntimeException('the first task');
        })->name('first')->everyMinute();
        $schedule->call(static fn() => throw new RuntimeException('the second task'))->name('second')->everyMinute();
        $schedule->call(static fn() => auth()->setUser(new GenericUser(['id' => 43])))->name('third')->everyMinute();
        $schedule->call(static fn() => throw new RuntimeException('the fourth task'))->name('fourth')->everyMinute();
        $this->artisan('schedule:run')->run();
        [$first, $second, $fourth] = $this->sentEvents();

        self::assertSame(['id' => '42', 'email' => 'ana@example.com'], $first['user']);
        self::assertSame(['of' => 'the first task'], $first['tags']);
        foreach ([$second, $fourth] as $event) {
            self::assertArrayNotHasKey('user', $event);
            self::assertArrayNotHasKey('tags', $event);
        }
    }

    public function test_the_report_rules_of_the_app_apply_to_a_scheduled_task(): void
    {
        $this->handler()->ignore(LogicException::class);
        $task = new Event($this->app->make(CacheEventMutex::class), 'php artisan comics:import');
        $this->failTask($task, new LogicException('in dontReport'));
        $this->failTask($task, new SilentException('ShouldntReport'));

        self::assertSame([], $this->sentEvents());
    }

    /**
     * Such a handler gives the package no exception. The README tells the app
     * to log it to the mothtrap channel or to send it.
     */
    public function test_a_handler_with_only_the_contract_can_send_the_failure_of_a_task(): void
    {
        $this->app->instance(ExceptionHandler::class, new class implements ExceptionHandler {
            public function report(\Throwable $e): void
            {
                if ($e->getMessage() === 'logged') {
                    Log::channel('mothtrap')->error('from the handler', ['exception' => $e]);
                } elseif ($e->getMessage() === 'captured') {
                    Mothtrap::captureException($e);
                }
            }

            public function shouldReport(\Throwable $e): bool
            {
                return true;
            }

            public function render($request, \Throwable $e): Response
            {
                return new Response();
            }

            public function renderForConsole($output, \Throwable $e): void {}
        });
        foreach (['not sent', 'logged', 'captured'] as $message) {
            $this->app->make(Schedule::class)->call(static fn() => throw new RuntimeException($message))->name($message)->everyMinute();
        }
        $this->artisan('schedule:run')->run();
        $events = $this->sentEvents();

        self::assertSame(['logged', 'captured'], array_map(static fn(array $event): string => $event['contexts']['schedule']['description'], $events));
        self::assertSame(['logged', 'captured'], array_map(static fn(array $event): string => $event['exceptions'][0]['message'], $events));
    }

    public function test_a_scheduled_task_uses_one_attempt_of_the_throttle_of_the_app(): void
    {
        $this->handler()->throttleUsing(static fn(RuntimeException $error): Limit => Limit::perMinute(1));
        $logged = 0;
        $this->handler()->reportable(static function (RuntimeException $error) use (&$logged): void {
            $logged++;
        });
        $task = new Event($this->app->make(CacheEventMutex::class), 'php artisan comics:import');
        $this->failTask($task, new RuntimeException('one'));
        $this->failTask($task, new RuntimeException('two'));

        self::assertSame(1, $logged);
        self::assertSame('one', $this->onlyEvent()['exceptions'][0]['message']);
    }

    public function test_a_failed_scheduled_task_sends_no_secret_of_its_command_line(): void
    {
        Artisan::command('sync:run {--password=} {--api-token=} {--page=}', fn(): int => 1);
        $schedule = $this->app->make(Schedule::class);
        $task = $schedule->command('sync:run', ['--password' => 'hunter2 two', '--page' => 2])->description('Sync --token hunter2');
        $task->command .= ' --api-token hunter2';
        // The text of ScheduleRunCommand.
        $error = new Exception("Scheduled command [{$task->command}] failed with exit code [1].", 0, new RuntimeException("Run {$task->command}"));
        self::assertSame(5, substr_count($error->getMessage() . $error->getPrevious()?->getMessage() . $task->description, 'hunter2'));
        $this->failTask($task, $error);
        // Laravel also logged the exception. The next event has this breadcrumb.
        $this->app['log']->error('next');
        $events = $this->sentEvents();

        self::assertCount(2, $events);
        foreach ($events as $index => $event) {
            foreach ($event['exceptions'] ?? [] as $n => $exception) {
                // The source lines of this test have the value.
                unset($events[$index]['exceptions'][$n]['stacktrace'], $events[$index]['exceptions'][$n]['frames']);
            }
        }
        self::assertStringNotContainsString('hunter2', (string) json_encode($events));
        self::assertStringContainsString("sync:run --password='[Filtered]' --page=", $events[0]['contexts']['schedule']['command']);
        self::assertStringEndsWith('--api-token [Filtered]', $events[0]['contexts']['schedule']['command']);
        self::assertStringEndsWith('--api-token [Filtered]', $events[0]['transaction']);
        self::assertStringEndsWith('--api-token [Filtered] failed with exit code [1].', $events[0]['exceptions'][0]['message']);
    }
}
