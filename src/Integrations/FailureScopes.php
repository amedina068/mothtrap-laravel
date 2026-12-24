<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Mothtrap\Client;
use Mothtrap\Scope;
use Throwable;
use WeakMap;

/**
 * Keeps the scope of a job or a scheduled task that threw, for the event of
 * its exception only. The app can catch the exception of a sync job and
 * continue. Then its next events must not have the data of the job.
 *
 * The app can keep the exception object longer than the request, for example
 * in a singleton. So forget() runs at the start of each request and each
 * worker job. Without it, an event can have the user of another request.
 *
 * @phpstan-type Failure array{scope: Scope, open: bool, later: list<array<string, mixed>>, known: list<string>}
 */
final class FailureScopes
{
    private const MAX_CHAIN = 50;

    private const MAX_BREADCRUMBS = 100;

    /**
     * - open: the job did not end, so its scope is still the current one.
     * - later: the breadcrumbs that came after the failure, from the scopes
     *   that ended since then.
     * - known: the breadcrumbs of the current scope that are not later ones.
     *
     * @var WeakMap<Throwable, Failure>
     */
    private WeakMap $failures;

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
        $this->failures = new WeakMap();
        $this->mechanisms = new WeakMap();
    }

    /**
     * Keeps the scope of a job that threw. The first scope wins. It is the
     * scope of the innermost job, and the exception comes from there.
     */
    public function keep(Throwable $exception, Scope $scope): void
    {
        $this->failures[$exception] ??= ['scope' => $scope, 'open' => true, 'later' => [], 'known' => []];
    }

    /**
     * Ends the scope of a job that threw this exception.
     *
     * @param  callable(): void  $popScope
     */
    public function end(Throwable $exception, callable $popScope): void
    {
        $failure = $this->failures[$exception] ?? null;
        if ($failure !== null && ! $failure['open']) {
            $failure['later'] = [...$failure['later'], ...self::after($failure['known'], $this->client->getScope()->getBreadcrumbs())];
        }
        $popScope();
        if ($failure !== null) {
            $failure['open'] = false;
            $failure['known'] = self::marks($this->client->getScope()->getBreadcrumbs());
            $this->failures[$exception] = $failure;
        }
    }

    /**
     * Keeps the data of a scheduled task. When a sync job of the task threw,
     * the event has the data of both.
     *
     * @param  array<string, mixed>  $context
     */
    public function keepTask(Throwable $exception, string $name, array $context): void
    {
        $failure = $this->failures[$exception] ?? null;
        if ($failure === null || $failure['open']) {
            $scope = (clone $this->client->getScope())->setTransaction($name);
            $failure = ['scope' => $scope, 'open' => false, 'later' => [], 'known' => self::marks($scope->getBreadcrumbs())];
            $this->failures[$exception] = $failure;
        }
        $failure['scope']->setContext('schedule', $context);
        $this->mechanisms[$exception] = 'laravel.schedule';
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function process(array $event, ?Throwable $hint): array
    {
        $failure = $this->find($hint);
        // The event already has the data of a scope that is open.
        if ($failure === null || $failure['open']) {
            return $event;
        }
        $own = $failure['scope']->applyTo([]);
        foreach (['user', 'tags', 'contexts', 'extra'] as $key) {
            if (is_array($own[$key] ?? null) && is_array($event[$key] ?? null)) {
                $own[$key] += $event[$key];
            }
        }
        // The older breadcrumbs of the caller are not from the job.
        $breadcrumbs = array_slice([
            ...$failure['scope']->getBreadcrumbs(),
            ...$failure['later'],
            ...self::after($failure['known'], is_array($event['breadcrumbs'] ?? null) ? array_values($event['breadcrumbs']) : []),
        ], -self::MAX_BREADCRUMBS);
        unset($own['breadcrumbs'], $event['breadcrumbs']);
        if ($breadcrumbs !== []) {
            $own['breadcrumbs'] = $breadcrumbs;
        }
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
     * The breadcrumbs that a scope got after its list had these marks. A full
     * scope loses its oldest breadcrumbs, so the list can start with the last
     * part of the marks only.
     *
     * @template T
     *
     * @param  list<string>  $known
     * @param  list<T>  $breadcrumbs
     * @return list<T>
     */
    private static function after(array $known, array $breadcrumbs): array
    {
        $marks = self::marks($breadcrumbs);
        while ($known !== [] && $known !== array_slice($marks, 0, count($known))) {
            array_shift($known);
        }

        return array_slice($breadcrumbs, count($known));
    }

    /**
     * The fields that the scrubber does not change.
     *
     * @param  list<mixed>  $breadcrumbs
     * @return list<string>
     */
    private static function marks(array $breadcrumbs): array
    {
        return array_map(static function (mixed $breadcrumb): string {
            $fields = is_array($breadcrumb) ? array_intersect_key($breadcrumb, ['timestamp' => 1, 'type' => 1, 'category' => 1, 'level' => 1]) : [];

            return (string) json_encode($fields);
        }, $breadcrumbs);
    }

    /**
     * The app can also put the exception of the job into a new exception.
     *
     * @return Failure|null
     */
    private function find(?Throwable $exception): ?array
    {
        for ($n = 0; $exception !== null && $n < self::MAX_CHAIN; $n++) {
            if (isset($this->failures[$exception])) {
                return $this->failures[$exception];
            }
            $exception = $exception->getPrevious();
        }

        return null;
    }
}
