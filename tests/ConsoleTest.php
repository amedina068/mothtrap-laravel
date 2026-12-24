<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests;

use Exception;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

final class ConsoleTest extends TestCase
{
    use WithConsoleEvents;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->booted(static function (): void {
            Artisan::command('contract:fail', function (): never {
                throw new RuntimeException('The command failed');
            });
            Artisan::command('contract:pass', function (): int {
                \Mothtrap\Laravel\Facades\Mothtrap::captureMessage('From a passing command');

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
            \Mothtrap\Laravel\Facades\Mothtrap::captureMessage('Before the inner command');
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
        $this->app['events']->dispatch(new ScheduledTaskFailed($task, new RuntimeException('Import failed')));
        $event = $this->onlyEvent();

        self::assertSame(['type' => 'laravel.schedule', 'handled' => false], $event['exceptions'][0]['mechanism']);
        self::assertSame('0 3 * * *', $event['contexts']['schedule']['expression']);
        self::assertStringContainsString('comics:import', $event['transaction']);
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
        $this->app['events']->dispatch(new ScheduledTaskFailed($task, $error));
        // Laravel also logs the exception. The next event has this breadcrumb.
        $this->app['log']->error($error->getMessage(), ['exception' => $error]);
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
        self::assertStringContainsString('sync:run --password=[Filtered] --page=', $events[0]['contexts']['schedule']['command']);
        self::assertStringEndsWith('--api-token [Filtered]', $events[0]['contexts']['schedule']['command']);
        self::assertStringEndsWith('--api-token [Filtered]', $events[0]['transaction']);
        self::assertStringEndsWith('--api-token [Filtered] failed with exit code [1].', $events[0]['exceptions'][0]['message']);
    }
}
