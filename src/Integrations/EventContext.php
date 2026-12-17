<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Integrations;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Rustybar\Client;
use Rustybar\Event\RequestCollector;
use Rustybar\Laravel\RustybarManager;
use Throwable;

/**
 * Adds the Laravel data to each event at capture time: the user, the
 * request, the route and the framework context. It also resets the scope
 * for each Octane request.
 */
final class EventContext
{
    private readonly Client $client;

    private readonly RequestCollector $collector;

    public function __construct(private readonly Container $app, private readonly RustybarManager $manager)
    {
        $this->client = $manager->client();
        $this->collector = new RequestCollector($this->client->options);
    }

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('exception_handler');
        $this->client->addEventProcessor($this->process(...));

        $events->listen(RouteMatched::class, function (RouteMatched $event): void {
            $route = $event->route;
            $this->client->getScope()
                ->setTransaction(self::transaction($event->request, $route))
                ->setContext('framework', $this->framework($route));
        });

        // Octane keeps the app between requests, so each request starts with
        // a clean scope and no pushed scope (audit P17).
        $events->listen('Laravel\Octane\Events\RequestReceived', function (): void {
            $this->client->reset();
        });
        $events->listen('Laravel\Octane\Events\RequestTerminated', function (): void {
            $this->client->flush();
        });
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public function process(array $event, ?Throwable $hint): array
    {
        $event = self::cutQueryExceptions($event);
        $event = $this->addUser($event);
        $event = $this->addRequest($event);
        $contexts = is_array($event['contexts'] ?? null) ? $event['contexts'] : [];
        if (! isset($contexts['framework']) && $this->app instanceof Application) {
            $contexts['framework'] = ['name' => 'laravel', 'version' => $this->app->version()];
            $event['contexts'] = $contexts;
        }

        return $event;
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function addUser(array $event): array
    {
        if (is_array($event['user'] ?? null) && isset($event['user']['id'])) {
            return $event;
        }
        $user = $this->currentUser();
        if ($user === null) {
            return $event;
        }
        $resolver = $this->manager->userResolver();
        if ($resolver !== null) {
            $fields = $resolver($user);
        } else {
            $id = $user->getAuthIdentifier();
            $fields = ['id' => is_int($id) ? $id : (is_scalar($id) ? (string) $id : null)];
            foreach (['email', 'name', 'username'] as $attribute) {
                $value = method_exists($user, 'getAttribute') ? $user->getAttribute($attribute) : ($user->{$attribute} ?? null);
                if (is_string($value)) {
                    $fields[$attribute] = $value;
                }
            }
        }
        if (is_array($fields)) {
            $existing = is_array($event['user'] ?? null) ? $event['user'] : [];
            $event['user'] = $existing + array_filter($fields, static fn(mixed $value): bool => $value !== null);
        }

        return $event;
    }

    private function currentUser(): ?Authenticatable
    {
        try {
            if (! $this->app->resolved('auth')) {
                return null;
            }
            $auth = $this->app->make('auth');
            if (! $auth->hasResolvedGuards()) {
                return null;
            }
            $user = $auth->guard()->user();

            return $user instanceof Authenticatable ? $user : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function addRequest(array $event): array
    {
        if (isset($event['request']) || ! $this->app->bound('request')) {
            return $event;
        }
        $request = $this->app->make('request');
        // A console command has a fake request with no route. Skip it.
        $inConsole = $this->app instanceof Application && $this->app->runningInConsole();
        if ($inConsole && $request->route() === null) {
            return $event;
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $first = $values[0] ?? null;
            if (is_string($first)) {
                $headers[strtolower((string) $name)] = $first;
            }
        }
        $data = [
            'method' => strtoupper($request->getMethod()),
            'url' => $request->url(),
        ];
        $query = $this->collector->queryData($request->query->all());
        if ($query !== []) {
            $data['query'] = $query;
        }
        $allowed = $this->collector->filterHeaders($headers);
        if ($allowed !== []) {
            $data['headers'] = $allowed;
        }
        [$body, $omitted] = $this->collector->body(
            strtolower((string) $request->headers->get('Content-Type', '')),
            (int) $request->headers->get('Content-Length', '0'),
            $request->request->all(),
            static fn(): string => (string) $request->getContent(),
        );
        if ($body !== null) {
            $data['body'] = $body;
        }
        if ($omitted !== null) {
            $data['body_omitted'] = $omitted;
        }
        $event['request'] = $data;

        if ($this->client->options->sendUserIp && $request->ip() !== null) {
            $user = is_array($event['user'] ?? null) ? $event['user'] : [];
            $user['ip_address'] = $request->ip();
            $event['user'] = $user;
        }
        $trace = RequestCollector::trace($request->headers->get('traceparent'));
        if ($trace !== null && ! isset($event['trace'])) {
            $event['trace'] = $trace;
        }
        $route = $request->route();
        if ($route instanceof Route) {
            $event['transaction'] ??= self::transaction($request, $route);
            $contexts = is_array($event['contexts'] ?? null) ? $event['contexts'] : [];
            $contexts['framework'] ??= $this->framework($route);
            $event['contexts'] = $contexts;
        }

        return $event;
    }

    /**
     * The message of a QueryException has the SQL with the bindings, for
     * example the email and the password hash of a user. The SDK sends the
     * message without that part (audit P1). The driver message stays, and
     * the scrubber filters the values in it.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private static function cutQueryExceptions(array $event): array
    {
        if (! is_array($event['exceptions'] ?? null)) {
            return $event;
        }
        foreach ($event['exceptions'] as $index => $exception) {
            if (is_array($exception) && is_string($exception['type'] ?? null) && is_string($exception['message'] ?? null)
                && is_a($exception['type'], QueryException::class, true)) {
                $exception['message'] = self::withoutSql($exception['message']);
                $event['exceptions'][$index] = $exception;
            }
        }

        return $event;
    }

    /**
     * Cuts the message at " (Connection: " (Laravel 11 and later) or at
     * " (SQL: " (older versions).
     */
    public static function withoutSql(string $message): string
    {
        $cut = null;
        foreach ([' (Connection: ', ' (SQL: '] as $marker) {
            $position = strpos($message, $marker);
            if ($position !== false && ($cut === null || $position < $cut)) {
                $cut = $position;
            }
        }

        return $cut === null ? $message : substr($message, 0, $cut);
    }

    public static function transaction(Request $request, Route $route): string
    {
        return strtoupper($request->getMethod()) . ' /' . ltrim($route->uri(), '/');
    }

    /**
     * @return array<string, string>
     */
    private function framework(Route $route): array
    {
        $context = ['name' => 'laravel'];
        if ($this->app instanceof Application) {
            $context['version'] = $this->app->version();
        }
        $name = $route->getName();
        if (is_string($name) && $name !== '') {
            $context['route_name'] = $name;
        }
        $context['route_uri'] = $route->uri();
        $action = $route->getActionName();
        if ($action !== 'Closure') {
            $context['action'] = $action;
        }

        return $context;
    }
}
