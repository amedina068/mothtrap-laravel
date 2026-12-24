<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Mothtrap\Client;
use Mothtrap\Level;
use Throwable;

/**
 * Gives each queue job its own scope with contexts.job and the job class as
 * the transaction. A sync job inside a job has its own scope too.
 *
 * The package never sends inside a job. The JobProcessed event is too early:
 * the queue removed the job, but the alarm of the job timeout still runs. The
 * worker stops the alarm before the Looping event, so the package sends in
 * that event. It also sends when the worker stops.
 *
 * When a job throws, the scope stays until the next job starts. So the
 * exception handler, which reports the exception after the JobFailed event,
 * still sees the job data. A sync job that throws gives control back to the
 * code that started it, so only its scope stays. Its hold of the send ends,
 * because a long command can catch the exception and continue.
 */
final class QueueIntegration
{
    /** @var list<array{job: Job, holds: bool, thrown: bool, failure: Throwable|null}> */
    private array $jobs = [];

    public function __construct(
        private readonly Container $app,
        private readonly Client $client,
        private readonly SendGate $gate,
        private readonly bool $breadcrumbs = true,
    ) {}

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('queue');
        $events->listen(JobProcessing::class, $this->gate->listener(function (JobProcessing $event): void {
            while ($this->jobs !== [] && $this->jobs[count($this->jobs) - 1]['thrown']) {
                $this->endJob();
            }
            $this->startJob($event->job, $event->connectionName);
        }));
        $events->listen(JobFailed::class, $this->gate->listener(function (JobFailed $event): void {
            if ($this->breadcrumbs) {
                $this->client->addBreadcrumb('Failed ' . $event->job->resolveName(), 'queue.job', 'default', Level::Error);
            }
            $index = $this->find($event->job);
            if ($index !== null && ! $this->jobs[$index]['thrown']) {
                $this->jobs[$index]['failure'] = $event->exception;
            }
        }));
        $events->listen(JobExceptionOccurred::class, $this->gate->listener(function (JobExceptionOccurred $event): void {
            $index = $this->find($event->job);
            if ($index === null) {
                return;
            }
            $job = $this->jobs[$index];
            if ($event->job instanceof SyncJob && $job['holds']) {
                $job['holds'] = false;
                $this->gate->open();
            }
            $job['thrown'] = true;
            array_splice($this->jobs, $index, 1, [$job]);
        }));
        $events->listen(JobProcessed::class, $this->gate->listener(function (JobProcessed $event): void {
            $index = $this->find($event->job);
            while ($index !== null && count($this->jobs) > $index) {
                $this->endJob();
            }
        }));
        $events->listen(Looping::class, $this->gate->listener(function (): void {
            $this->endAllJobs();
            $this->gate->flush();
        }));
        $events->listen(WorkerStopping::class, $this->gate->listener(function (): void {
            $this->endAllJobs();
            $this->gate->flush();
        }));
    }

    public function endAllJobs(): void
    {
        while ($this->jobs !== []) {
            $this->endJob();
        }
    }

    private function startJob(Job $job, string $connection): void
    {
        $this->jobs[] = ['job' => $job, 'holds' => true, 'thrown' => false, 'failure' => null];
        $this->gate->close();
        $scope = $this->client->pushScope();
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
        $scope->setTransaction($name)->setContext('job', $context);
        if ($this->breadcrumbs) {
            $this->client->addBreadcrumb('Processing ' . $name, 'queue.job');
        }
    }

    private function endJob(): void
    {
        $job = array_pop($this->jobs);
        if ($job === null) {
            return;
        }
        try {
            if (! $job['thrown'] && $job['failure'] !== null) {
                $this->captureFailure($job['failure']);
            }
        } finally {
            $this->client->popScope();
            if ($job['holds']) {
                $this->gate->open();
            }
        }
    }

    /**
     * A job that calls $this->fail() throws nothing, and neither does a job
     * that the worker stops at its timeout. So Laravel does not report these
     * exceptions. The dontReport list of the app applies.
     */
    private function captureFailure(Throwable $exception): void
    {
        if ($this->app->make(ExceptionHandler::class)->shouldReport($exception)) {
            $this->client->captureException($exception, ['type' => 'laravel.queue', 'handled' => false]);
        }
    }

    private function find(Job $job): ?int
    {
        foreach ($this->jobs as $index => $entry) {
            if ($entry['job'] === $job) {
                return $index;
            }
        }

        return null;
    }
}
