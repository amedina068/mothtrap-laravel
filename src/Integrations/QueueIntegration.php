<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Log\Context\Events\ContextHydrated;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Mothtrap\Client;
use Mothtrap\Level;
use Mothtrap\Scope;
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
 * code that started it, and that code can catch the exception and continue. So
 * its scope and its hold of the send end. Its breadcrumbs go to the scope of
 * that code, and FailureScopes keeps its other data for the event of the
 * exception.
 */
final class QueueIntegration
{
    /** @var list<array{job: Job, scope: Scope, thrown: Throwable|null, failure: Throwable|null}> */
    private array $jobs = [];

    public function __construct(
        private readonly Container $app,
        private readonly Client $client,
        private readonly SendGate $gate,
        private readonly FailureScopes $failures,
        private readonly AuthUser $authUser,
        private readonly bool $breadcrumbs = true,
    ) {}

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('queue');
        // Laravel fires both before JobProcessing comes here.
        foreach ([JobPopping::class => true, ContextHydrated::class => false] as $name => $isSearch) {
            $events->listen($name, $this->gate->listener(function () use ($isSearch): void {
                $this->endThrownJobs();
                $this->authUser->beforeJob($isSearch);
            }));
        }
        $events->listen(JobProcessing::class, $this->gate->listener(function (JobProcessing $event): void {
            $this->endThrownJobs();
            // A worker job is not a part of the work before it. A worker does
            // not fire the Looping event in each case.
            if (! $event->job instanceof SyncJob) {
                $this->failures->forget();
            }
            $this->startJob($event->job, $event->connectionName);
        }));
        $events->listen(JobFailed::class, $this->gate->listener(function (JobFailed $event): void {
            if ($this->breadcrumbs) {
                $this->client->addBreadcrumb('Failed ' . $event->job->resolveName(), 'queue.job', 'default', Level::Error);
            }
            $index = $this->find($event->job);
            if ($index === null) {
                return;
            }
            if ($this->jobs[$index]['thrown'] === null) {
                $this->jobs[$index]['failure'] = $event->exception;
            } elseif ($event->job instanceof SyncJob) {
                $this->endJobsFrom($index);
            }
        }));
        $events->listen(JobExceptionOccurred::class, $this->gate->listener(function (JobExceptionOccurred $event): void {
            $index = $this->find($event->job);
            if ($index === null) {
                return;
            }
            $this->jobs[$index]['thrown'] = $event->exception;
            // Laravel then calls the failed() method of the job and fires
            // JobFailed. It does not when the job already failed or is deleted.
            if ($event->job instanceof SyncJob && ($event->job->hasFailed() || $event->job->isDeleted())) {
                $this->endJobsFrom($index);
            }
        }));
        $events->listen(JobProcessed::class, $this->gate->listener(function (JobProcessed $event): void {
            $index = $this->find($event->job);
            if ($index !== null) {
                $this->endJobsFrom($index);
            }
        }));
        $events->listen(Looping::class, $this->gate->listener(function (): void {
            $this->endAllJobs();
            $this->failures->forget();
            $this->gate->flush();
        }));
        $events->listen(WorkerStopping::class, $this->gate->listener(function (): void {
            $this->endAllJobs();
            $this->gate->flush();
        }));
    }

    /**
     * Ends the last job when it threw. See the comment of this class.
     */
    private function endThrownJobs(): void
    {
        while ($this->jobs !== [] && $this->jobs[count($this->jobs) - 1]['thrown'] !== null) {
            $this->endJob();
        }
    }

    public function endAllJobs(): void
    {
        while ($this->jobs !== []) {
            $this->endJob();
        }
    }

    /**
     * Ends this job and the jobs that it started.
     */
    private function endJobsFrom(int $index): void
    {
        while (count($this->jobs) > $index) {
            $this->endJob();
        }
    }

    /**
     * @param  mixed  $connection  The name of the connection. The app can use a number, or a queue with no name.
     */
    private function startJob(Job $job, mixed $connection): void
    {
        $this->gate->close();
        $scope = $this->client->pushScope();
        if ($job instanceof SyncJob) {
            $this->authUser->startSyncJob();
        } else {
            $this->authUser->startWork();
        }
        $this->jobs[] = ['job' => $job, 'scope' => $scope, 'thrown' => null, 'failure' => null];
        $name = (string) $job->resolveName();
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
            if ($job['thrown'] === null && $job['failure'] !== null) {
                $this->captureFailure($job['failure']);
            }
        } finally {
            // After Mothtrap::reset() in the job, the current scope is the base
            // scope. It has the data that the job set after the reset, and the
            // scope of the job has the old data.
            $open = $this->client->getScope() === $job['scope'];
            $this->client->popScope();
            $sync = $job['job'] instanceof SyncJob;
            if (! $sync) {
                $this->authUser->endWork();
            }
            if ($open && $sync && $job['thrown'] !== null) {
                $this->failures->keep($job['thrown'], $job['scope']);
                foreach ($job['scope']->getBreadcrumbs() as $breadcrumb) {
                    $this->client->getScope()->addBreadcrumb($breadcrumb);
                }
            } elseif (! $open && ! $sync) {
                // The next job of the worker must not have this data.
                $this->client->getScope()->clear();
            }
            $this->gate->open();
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
            $this->client->captureException($exception, ['type' => 'laravel.queue', 'handled' => false], (new AppExceptions($this->app))->level($exception));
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
