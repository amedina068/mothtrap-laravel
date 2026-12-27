<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Mothtrap\Client;
use Mothtrap\Level;
use Mothtrap\Scope;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Throwable;

/**
 * Adds contexts.command and the command name as the transaction, and
 * contexts.schedule to the exception of a scheduled task. Each scheduled task
 * has its own scope. The package sends
 * when the first command of the process ends, not when a command that another
 * command calls ends.
 *
 * A web request can also run a command, with Artisan::call(). Then the user
 * waits for the response, so the package sends after the response.
 */
final class ConsoleIntegration
{
    private int $running = 0;

    /** The scope of the scheduled task that runs, or of the last one. */
    private ?Scope $taskScope = null;

    /** The number of commands that run around the task. */
    private int $taskDepth = 0;

    public function __construct(
        private readonly Application $app,
        private readonly Client $client,
        private readonly SendGate $gate,
        private readonly FailureScopes $failures,
        private readonly AuthUser $authUser,
        private readonly bool $breadcrumbs = true,
    ) {}

    /**
     * True for a command line that a person typed wrong in a terminal, for
     * example an unknown command or a missing argument. The person sees the
     * message. In a cron job or a deploy script, the same error makes an event.
     */
    public static function isTypingError(Throwable $exception): bool
    {
        if (! $exception instanceof ExceptionInterface || PHP_SAPI !== 'cli' || ! defined('STDIN')
            || ! function_exists('stream_isatty') || ! stream_isatty(STDIN)) {
            return false;
        }
        foreach ($exception->getTrace() as $entry) {
            // The command ran, so the exception comes from its code.
            if ($entry['function'] === 'execute' && is_a($entry['class'] ?? '', Command::class, true)) {
                return false;
            }
        }

        return true;
    }

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('console');

        $events->listen(CommandStarting::class, $this->gate->listener(function (CommandStarting $event): void {
            $this->running++;
            if ($event->command === '') {
                return;
            }
            $this->client->getScope()
                ->setTransaction($event->command)
                ->setContext('command', ['name' => $event->command]);
            if ($this->breadcrumbs) {
                $this->client->addBreadcrumb('Starting ' . $event->command, 'console.command');
            }
        }));

        $events->listen(CommandFinished::class, $this->gate->listener(function (CommandFinished $event): void {
            $this->running = max(0, $this->running - 1);
            if ($this->running < $this->taskDepth) {
                $this->endTask();
            }
            if ($event->command === '') {
                return;
            }
            $this->client->getScope()->setContext('command', ['name' => $event->command, 'exit_code' => $event->exitCode]);
            if ($this->breadcrumbs) {
                $this->client->addBreadcrumb(
                    sprintf('Finished %s with exit code %d', $event->command, $event->exitCode),
                    'console.command',
                    'default',
                    $event->exitCode === 0 ? Level::Info : Level::Error,
                );
            }
            // Under Octane, this is false in each worker, and SendGate is closed
            // during a request.
            if ($this->running === 0 && $this->app->runningInConsole()) {
                $this->gate->flush();
            }
        }));

        $events->listen(ScheduledTaskStarting::class, $this->gate->listener(function (): void {
            $this->failures->forget();
            $this->startTask();
        }));

        // Laravel gives the exception to the exception handler right after this
        // event. So the rules of the app apply one time: dontReport,
        // ShouldntReport and throttle(). A call of shouldReport() here uses one
        // attempt of the throttle, and then the log of the app has no entry.
        $events->listen(ScheduledTaskFailed::class, $this->gate->listener(function (ScheduledTaskFailed $event): void {
            $task = $event->task;
            $this->failures->keepTask(
                $event->exception,
                (string) ($task->command ?? $task->description ?? 'scheduled task'),
                ['command' => $task->command, 'description' => $task->description, 'expression' => $task->expression],
            );
        }));
    }

    /**
     * Each task has its own scope, because schedule:run runs its closures in
     * one process. The scope stays after the end of the task: Laravel reports
     * the exception of the task after the ScheduledTaskFailed event.
     */
    private function startTask(): void
    {
        $this->endTask();
        $breadcrumbs = $this->client->getScope()->getBreadcrumbs();
        $this->taskScope = $this->client->pushScope();
        $this->taskDepth = $this->running;
        foreach ($breadcrumbs as $breadcrumb) {
            $this->taskScope->addBreadcrumb($breadcrumb);
        }
        $this->authUser->startWork();
    }

    private function endTask(): void
    {
        if ($this->taskScope === null) {
            return;
        }
        // After Mothtrap::reset() in the task, the current scope is the base
        // scope, and it has the data that the task set after the reset.
        if ($this->client->getScope() === $this->taskScope) {
            $this->client->popScope();
        } else {
            $this->client->getScope()->clear();
        }
        $this->taskScope = null;
        $this->taskDepth = 0;
        $this->authUser->endWork();
    }
}
