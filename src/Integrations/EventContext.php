<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Mothtrap\Client;
use Mothtrap\Event\RequestCollector;
use Mothtrap\Laravel\MothtrapManager;
use Throwable;

/**
 * Adds the Laravel data to each event at capture time: the user, the
 * request, the route and the framework context.
 */
final class EventContext
{
    private readonly Client $client;

    private readonly RequestCollector $collector;

    public function __construct(
        private readonly Container $app,
        private readonly MothtrapManager $manager,
        private readonly SendGate $gate,
    ) {
        $this->client = $manager->client();
        $this->collector = new RequestCollector($this->client->options);
    }

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('exception_handler');
        $this->client->addEventProcessor($this->process(...));

        $events->listen(RouteMatched::class, $this->gate->listener(function (RouteMatched $event): void {
            $route = $event->route;
            $this->client->getScope()
                ->setTransaction(self::transaction($event->request, $route))
                ->setContext('framework', $this->framework($route));
        }));
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    public function process(array $event, ?Throwable $hint): array
    {
        $event = self::cutSql($event);
        // The user and the request come from the code of the app, for example
        // a guard. If one of them fails, the event goes without it.
        foreach ([$this->addUser(...), $this->addRequest(...)] as $add) {
            try {
                $event = $add($event);
            } catch (Throwable $error) {
                $this->client->logger()->error('The event has no user or no request data: ' . $error->getMessage());
            }
        }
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
        $fields = $this->userFields();
        if ($fields !== []) {
            $existing = is_array($event['user'] ?? null) ? $event['user'] : [];
            $event['user'] = $existing + $fields;
        }

        return $event;
    }

    /**
     * Reads the user that the app already loaded. It never loads the user:
     * the query can be slow, and it can fail again for the same reason as the
     * query that made this event.
     *
     * When the app did not load the user, the id of the session is there with
     * no query. A resolver of the app needs the user, so it gets no id.
     *
     * @return array<mixed>
     */
    private function userFields(): array
    {
        if (! $this->app->resolved('auth')) {
            return [];
        }
        $auth = $this->app->make('auth');
        if (! $auth->hasResolvedGuards()) {
            return [];
        }
        $guard = $auth->guard();
        $resolver = $this->manager->userResolver();
        $user = $guard->hasUser() ? $guard->user() : null;
        if ($user instanceof Authenticatable) {
            $fields = $resolver !== null ? $resolver($user) : $this->defaultFields($user);

            return array_filter(is_array($fields) ? $fields : [], static fn(mixed $value): bool => $value !== null);
        }
        if ($resolver === null && $guard instanceof SessionGuard && $guard->getSession()->isStarted()) {
            $id = $guard->getSession()->get($guard->getName());

            return is_int($id) || is_string($id) ? ['id' => $id] : [];
        }

        return [];
    }

    /**
     * Reads only the fields that the options allow. For a model, it reads
     * only an attribute that the query loaded. Another attribute can throw
     * (Model::shouldBeStrict()), or its accessor can make a query.
     *
     * @return array<string, mixed>
     */
    private function defaultFields(Authenticatable $user): array
    {
        $id = $user->getAuthIdentifier();
        $fields = ['id' => is_int($id) ? $id : (is_scalar($id) ? (string) $id : null)];
        $options = $this->client->options;
        foreach (['email' => $options->sendUserEmail, 'name' => $options->sendUserName, 'username' => $options->sendUserName] as $attribute => $allowed) {
            if (! $allowed || ($user instanceof Model && ! array_key_exists($attribute, $user->getAttributes()))) {
                continue;
            }
            $value = $user instanceof Model ? $user->getAttribute($attribute) : ($user->{$attribute} ?? null);
            if (is_string($value)) {
                $fields[$attribute] = $value;
            }
        }

        return $fields;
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
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private static function cutSql(array $event): array
    {
        $exceptions = is_array($event['exceptions'] ?? null) ? $event['exceptions'] : [];
        foreach ($exceptions as $index => $exception) {
            if (is_array($exception) && is_string($exception['message'] ?? null)) {
                $exception['message'] = is_string($exception['type'] ?? null) && is_a($exception['type'], QueryException::class, true)
                    ? SqlText::cutQueryException($exception['message'])
                    : SqlText::cutMessage($exception['message']);
                $exceptions[$index] = $exception;
            }
        }
        if ($exceptions !== []) {
            $event['exceptions'] = $exceptions;
        }
        foreach (['message', 'extra', 'contexts', 'breadcrumbs'] as $key) {
            if (isset($event[$key])) {
                $event[$key] = SqlText::cut($event[$key]);
            }
        }

        return $event;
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
