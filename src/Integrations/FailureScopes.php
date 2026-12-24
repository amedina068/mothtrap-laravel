<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Mothtrap\Client;
use Mothtrap\Scope;
use Throwable;
use WeakMap;

/**
 * Keeps the scope of a sync job or a scheduled task that threw, for the event
 * of its exception only. The app can catch the exception and continue. Then
 * its next events must not have the data of the job.
 */
final class FailureScopes
{
    private const MAX_CHAIN = 50;

    /** @var WeakMap<Throwable, Scope> */
    private WeakMap $scopes;

    /** @var WeakMap<Throwable, string> */
    private WeakMap $mechanisms;

    public function __construct(private readonly Client $client)
    {
        $this->scopes = new WeakMap();
        $this->mechanisms = new WeakMap();
    }

    public function register(): void
    {
        $this->client->addEventProcessor($this->process(...));
    }

    /**
     * The first scope wins. It is the scope of the innermost job, and the
     * exception comes from there.
     */
    public function keep(Throwable $exception, Scope $scope): void
    {
        $this->scopes[$exception] ??= $scope;
    }

    /**
     * Keeps the data of a scheduled task. When a sync job of the task threw,
     * the event has the data of both.
     *
     * @param  array<string, mixed>  $context
     */
    public function keepTask(Throwable $exception, string $name, array $context): void
    {
        $scope = $this->scopes[$exception] ?? null;
        if ($scope === null) {
            $scope = (clone $this->client->getScope())->setTransaction($name);
            $this->scopes[$exception] = $scope;
        }
        $scope->setContext('schedule', $context);
        $this->mechanisms[$exception] = 'laravel.schedule';
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function process(array $event, ?Throwable $hint): array
    {
        $scope = $this->find($hint);
        if ($scope === null) {
            return $event;
        }
        $own = $scope->applyTo([]);
        foreach (['user', 'tags', 'contexts', 'extra'] as $key) {
            if (is_array($own[$key] ?? null) && is_array($event[$key] ?? null)) {
                $own[$key] += $event[$key];
            }
        }
        // The breadcrumbs of the caller are not from the job.
        unset($event['breadcrumbs']);
        $event = $own + $event;
        $mechanism = $hint === null ? null : $this->mechanisms[$hint] ?? null;
        if ($mechanism !== null && is_array($event['exceptions'] ?? null)) {
            foreach ($event['exceptions'] as $index => $exception) {
                if (is_array($exception) && is_array($exception['mechanism'] ?? null) && ($exception['mechanism']['type'] ?? null) === 'laravel.exception_handler') {
                    $exception['mechanism']['type'] = $mechanism;
                    $event['exceptions'][$index] = $exception;
                }
            }
        }

        return $event;
    }

    /**
     * The app can also put the exception of the job into a new exception.
     */
    private function find(?Throwable $exception): ?Scope
    {
        for ($n = 0; $exception !== null && $n < self::MAX_CHAIN; $n++) {
            if (isset($this->scopes[$exception])) {
                return $this->scopes[$exception];
            }
            $exception = $exception->getPrevious();
        }

        return null;
    }
}
