<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Integrations;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Contracts\Events\Dispatcher;
use Rustybar\Client;
use Rustybar\Level;

/**
 * Adds contexts.command and the command name as the transaction, and sends
 * the failure of a scheduled task.
 */
final class ConsoleIntegration
{
    public function __construct(
        private readonly Client $client,
        private readonly bool $breadcrumbs = true,
    ) {}

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('console');

        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === '') {
                return;
            }
            $this->client->getScope()
                ->setTransaction($event->command)
                ->setContext('command', ['name' => $event->command]);
            if ($this->breadcrumbs) {
                $this->client->addBreadcrumb('Starting ' . $event->command, 'console.command');
            }
        });

        $events->listen(CommandFinished::class, function (CommandFinished $event): void {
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
            $this->client->flush();
        });

        $events->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            $task = $event->task;
            $name = $task->command ?? $task->description ?? 'scheduled task';
            $this->client->withScope(function (\Rustybar\Scope $scope) use ($event, $task, $name): void {
                $scope->setTransaction($name)
                    ->setContext('schedule', ['command' => $task->command, 'description' => $task->description, 'expression' => $task->expression]);
                $this->client->captureException($event->exception, ['type' => 'laravel.schedule', 'handled' => false]);
            });
        });
    }
}
