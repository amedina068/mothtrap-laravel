<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Integrations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Rustybar\Client;

/**
 * Gives each queue job its own scope with contexts.job and the job class as
 * the transaction. The scope ends when the next job starts or when the job
 * passed. So the exception handler, which reports a failed job after the
 * JobFailed event, still sees the job data.
 */
final class QueueIntegration
{
    private bool $inJob = false;

    public function __construct(
        private readonly Container $app,
        private readonly Client $client,
        private readonly bool $breadcrumbs = true,
    ) {}

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('queue');

        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->endJob(false);
            $this->startJob($event->job, $event->connectionName);
        });
        $events->listen(JobProcessed::class, function (): void {
            $this->endJob(true);
        });
        $events->listen(JobFailed::class, function (JobFailed $event): void {
            if ($this->breadcrumbs) {
                $this->client->addBreadcrumb('Failed ' . $event->job->resolveName(), 'queue.job', 'default', \Rustybar\Level::Error);
            }
        });
        $events->listen(Looping::class, function (): void {
            $this->endJob(true);
        });
        $events->listen(WorkerStopping::class, function (): void {
            $this->endJob(true);
        });
    }

    private function startJob(Job $job, string $connection): void
    {
        $this->inJob = true;
        $name = $job->resolveName();
        $context = [
            'name' => $name,
            'queue' => $job->getQueue(),
            'connection' => $connection,
            'attempts' => $job->attempts(),
        ];
        $id = $job->getJobId();
        if ($id !== '') {
            $context['id'] = $id;
        }
        $maxTries = $job->maxTries();
        if ($maxTries !== null) {
            $context['max_tries'] = $maxTries;
        }
        $this->client->pushScope()->setTransaction($name)->setContext('job', $context);
        if ($this->breadcrumbs) {
            $this->client->addBreadcrumb('Processing ' . $name, 'queue.job');
        }
    }

    private function endJob(bool $flush): void
    {
        if ($this->inJob) {
            $this->client->popScope();
            $this->inJob = false;
        }
        if ($flush && $this->app instanceof Application && $this->app->runningInConsole()) {
            $this->client->flush();
        }
    }
}
