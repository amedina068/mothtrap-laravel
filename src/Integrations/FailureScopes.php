<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Mothtrap\Client;
use Mothtrap\Scope;
use Throwable;
use WeakMap;

/**
 * Keeps the data of a sync job or a scheduled task that threw, for the event
 * of that exception object only. The scope of the job is gone when the app
 * reports the exception.
 *
 * A new exception that has the kept one as its previous exception gets no
 * data. The code that made it can be another job or another request.
 */
final class FailureScopes
{
    /** @var WeakMap<Throwable, array<mixed>> The event fields. */
    private WeakMap $fields;

    /** @var WeakMap<Throwable, string> */
    private WeakMap $mechanisms;

    public function __construct(private readonly Client $client)
    {
        $this->forget();
    }

    public function register(): void
    {
        $this->client->addEventProcessor($this->process(...));
    }

    public function forget(): void
    {
        $this->fields = new WeakMap();
        $this->mechanisms = new WeakMap();
    }

    /**
     * The first scope wins. It is the scope of the innermost job, and the
     * exception comes from there. The breadcrumbs are in the scope of the
     * caller.
     */
    public function keep(Throwable $exception, Scope $scope): void
    {
        $this->fields[$exception] ??= array_diff_key($scope->applyTo([]), ['breadcrumbs' => 1]);
    }

    /**
     * Keeps the data of a scheduled task. When a sync job of the task threw,
     * the event has the data of both.
     *
     * @param  array<string, mixed>  $context
     */
    public function keepTask(Throwable $exception, string $name, array $context): void
    {
        $fields = $this->fields[$exception] ?? ['transaction' => $name];
        $contexts = is_array($fields['contexts'] ?? null) ? $fields['contexts'] : [];
        $fields['contexts'] = ['schedule' => $context] + $contexts;
        $this->fields[$exception] = $fields;
        $this->mechanisms[$exception] = 'laravel.schedule';
    }

    /**
     * The transaction that the event of this exception gets, or null.
     */
    public function transaction(?Throwable $exception): ?string
    {
        $transaction = $exception === null ? null : $this->fields[$exception]['transaction'] ?? null;

        return is_string($transaction) ? $transaction : null;
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function process(array $event, ?Throwable $hint): array
    {
        if ($hint === null || ! isset($this->fields[$hint])) {
            return $event;
        }
        $fields = $this->fields[$hint];
        foreach (['tags', 'contexts', 'extra'] as $key) {
            if (is_array($fields[$key] ?? null) && is_array($event[$key] ?? null)) {
                $fields[$key] += $event[$key];
            }
        }
        $event = $fields + $event;
        $mechanism = $this->mechanisms[$hint] ?? null;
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
}
