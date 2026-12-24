<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Auth\SessionGuard;
use Illuminate\Container\Container as CurrentContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Mothtrap\Client;
use Mothtrap\Event\EventArray;
use Mothtrap\Event\RequestCollector;
use Mothtrap\Event\SourceReader;
use Mothtrap\Laravel\EarlyCalls;
use Mothtrap\Laravel\Logging\MothtrapLogHandler;
use Mothtrap\Laravel\MothtrapManager;
use ReflectionClass;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

/**
 * Adds the Laravel data to each event at capture time: the user, the
 * request, the route and the framework context.
 */
final class EventContext
{
    private readonly Client $client;

    private readonly RequestCollector $collector;

    private ?EventCleaner $cleaner = null;

    private ?BladeFrames $blade = null;

    public function __construct(
        private readonly Container $app,
        private readonly MothtrapManager $manager,
        private readonly SendGate $gate,
        private readonly bool $sendsAppContext = true,
    ) {
        $this->client = $manager->client();
        $this->collector = new RequestCollector($this->client->options);
    }

    public function register(Dispatcher $events): void
    {
        $this->client->addIntegration('exception_handler');
        $this->client->addEventProcessor($this->process(...));
        $this->client->resolveTransactionUsing($this->transactionOf(...));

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
        // A healthy request does not need these objects.
        $options = $this->client->options;
        if ($this->cleaner === null || $this->blade === null) {
            $scrubber = $options->scrub ? RequestCollector::scrubber($options) : null;
            $this->cleaner = new EventCleaner($scrubber);
            $this->blade = new BladeFrames($options, new SourceReader($scrubber), $scrubber);
        }
        if ($this->sendsAppContext) {
            $event = $this->addAppContext($event, $hint);
        }
        $event = $this->cleaner->clean($event);
        // The user and the request come from the code of the app, for example
        // a guard. If one of them fails, the event goes without it.
        foreach ([$this->addUser(...), $this->addRequest(...)] as $add) {
            try {
                $event = $add($event);
            } catch (Throwable $error) {
                $this->client->logger()->error('The event has no user or no request data: ' . $error->getMessage());
            }
        }
        $event = $this->changeFrames($event, $hint, $this->blade);
        $event = $this->addDatabase($event, $hint);
        $contexts = is_array($event['contexts'] ?? null) ? $event['contexts'] : [];
        if (! isset($contexts['framework']) && $this->app instanceof Application) {
            $contexts['framework'] = ['name' => 'laravel', 'version' => $this->app->version()];
            $event['contexts'] = $contexts;
        }

        return $event;
    }

    /**
     * Adds the data that the app gives to its own log: the context of the
     * exception, and the visible data of the Context facade. The app hides
     * the other data of the facade from its log, so the SDK does not read it.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function addAppContext(array $event, ?Throwable $hint): array
    {
        try {
            $context = $hint === null ? [] : (new AppExceptions($this->app))->context($hint);
            $extra = is_array($event['extra'] ?? null) ? $event['extra'] : [];
            if ($context !== [] && ! isset($extra['exception_context'])) {
                // The SDK keeps the first values of extra, so the data that the
                // app gave to the event comes first.
                $event['extra'] = $extra + ['exception_context' => $context];
                $this->client->removeFirst(['extra', 'exception_context']);
            }
        } catch (Throwable $error) {
            $this->client->logger()->error('The event has no exception context: ' . $error->getMessage());
        }
        try {
            // Under Octane, each request has its own container with its own data.
            $app = CurrentContainer::getInstance();
            $data = $app->bound(Repository::class) ? $app->make(Repository::class)->all() : [];
            if ($data !== []) {
                $contexts = is_array($event['contexts'] ?? null) ? $event['contexts'] : [];
                $own = is_array($contexts['laravel'] ?? null) ? $contexts['laravel'] : [];
                $contexts['laravel'] = $own + $data;
                $event['contexts'] = $contexts;
                $this->client->removeFirst(...($own === [] ? [['contexts', 'laravel']] : array_map(
                    static fn(int|string $key): array => ['contexts', 'laravel', (string) $key],
                    array_keys(array_diff_key($data, $own)),
                )));
            }
        } catch (Throwable $error) {
            $this->client->logger()->error('The event has no data of the Context facade: ' . $error->getMessage());
        }

        return $event;
    }

    /**
     * The transaction that process() and FailureScopes give to an event. The
     * option ignore_transactions needs it before the SDK builds the event.
     */
    private function transactionOf(?string $current, ?Throwable $hint): ?string
    {
        $kept = $this->manager->failures()->transaction($hint);
        if ($kept !== null) {
            return $kept;
        }
        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        $route = $request instanceof Request ? $request->route() : null;
        if (! $request instanceof Request || ! $route instanceof Route) {
            return $current;
        }
        $transaction = self::transaction($request, $route);
        $component = ($current ?? $transaction) === $transaction ? self::livewireComponent($request) : null;

        return $component !== null ? 'livewire ' . $component : $current ?? $transaction;
    }

    /**
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function changeFrames(array $event, ?Throwable $hint, BladeFrames $blade): array
    {
        if ($hint instanceof FatalError) {
            $event = $this->addFatalTrace($event, $hint);
        }
        $event = self::withoutLogFrames($event);
        $change = $blade->change(...);
        $event = EventArray::mapKey($event, 'stacktrace', static fn(array $stacktrace): array => EventArray::mapEach($stacktrace, 'frames', $change));

        return EventArray::mapEach($event, 'exceptions', static fn(array $exception): array => EventArray::mapEach($exception, 'frames', $change));
    }

    /**
     * With attach_stacktrace, the stack of a log line starts in the log handler.
     * The event starts at the log call. A line that waited for boot() has no
     * stack, because the stack is the one of boot().
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private static function withoutLogFrames(array $event): array
    {
        $frames = is_array($event['stacktrace'] ?? null) && is_array($event['stacktrace']['frames'] ?? null) ? array_values($event['stacktrace']['frames']) : [];
        $file = static fn(mixed $frame): string => is_array($frame) && is_string($frame['abs_path'] ?? null) ? $frame['abs_path'] : '';
        if ($file($frames[0] ?? null) !== (new ReflectionClass(MothtrapLogHandler::class))->getFileName()) {
            return $event;
        }
        $package = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        while ($frames !== [] && (str_starts_with($file($frames[0]), $package)
            || preg_match('~[/\\\\](?:monolog[/\\\\]monolog|Illuminate[/\\\\](?:Log|Support[/\\\\]Facades|Foundation[/\\\\]helpers\.php))~', $file($frames[0])) === 1)) {
            $frame = array_shift($frames);
            if (is_array($frame) && ($frame['function'] ?? null) === EarlyCalls::class . '::start') {
                $frames = [];
            }
        }
        if ($frames === []) {
            unset($event['stacktrace']);
        } else {
            $event['stacktrace'] = ['frames' => $frames];
        }

        return $event;
    }

    /**
     * PHP 8.5 and later give the stack of a fatal error. The FatalError of
     * Laravel does not have it.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function addFatalTrace(array $event, FatalError $error): array
    {
        /** @var array{message: string, file: string, line: int, trace?: array<int, array<string, mixed>>}|null $last */
        $last = function_exists('error_get_last') ? error_get_last() : null;
        if (! isset($last['trace']) || $last['file'] !== $error->getFile() || $last['line'] !== $error->getLine()) {
            return $event;
        }
        $frames = $this->client->eventFactory()->stacktrace()->build($last['file'], $last['line'], $last['trace']);

        return EventArray::mapEach($event, 'exceptions', static function (array $exception) use ($frames): array {
            if (is_array($exception['frames'] ?? null) && count($exception['frames']) < count($frames)) {
                $exception['frames'] = $frames;
            }

            return $exception;
        });
    }

    /**
     * Adds the connection and the SQL of a database error. The SQL has "?" and
     * not the values. The method reads the stored properties, because the app
     * can extend the exception.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function addDatabase(array $event, ?Throwable $hint): array
    {
        for ($error = $hint, $depth = 0; $error !== null && $depth < 10; $error = $error->getPrevious(), $depth++) {
            if (! $error instanceof QueryException) {
                continue;
            }
            $values = get_mangled_object_vars($error);
            $connection = is_string($values['connectionName'] ?? null) ? $values['connectionName'] : '';
            $sql = is_string($values["\0*\0sql"] ?? null) ? $values["\0*\0sql"] : '';
            $details = $values["\0*\0connectionDetails"] ?? null;
            $driver = is_array($details) && is_string($details['driver'] ?? null) ? $details['driver'] : $this->driver($connection);
            $event['contexts'] = (is_array($event['contexts'] ?? null) ? $event['contexts'] : []) + ['database' => array_filter([
                'connection' => $connection,
                'sql' => SqlText::withoutValues($sql, $driver),
            ])];
            break;
        }

        return $event;
    }

    /**
     * The driver of a connection. The URL of a connection can have another
     * driver than its config, so the open connection comes first.
     */
    private function driver(string $name): string
    {
        $manager = $this->app->resolved('db') ? $this->app->make('db') : null;
        $connection = $manager instanceof DatabaseManager ? ($manager->getConnections()[$name] ?? null) : null;
        $config = $this->app->make('config')->get('database.connections.' . $name);
        $driver = match (true) {
            $connection instanceof Connection => $connection->getConfig('driver'),
            is_array($config) && empty($config['url']) => $config['driver'] ?? null,
            default => null,
        };

        return is_string($driver) ? $driver : '';
    }

    /**
     * All the components of Livewire use one route. If the request is for one
     * component, its name becomes the transaction.
     *
     * @param  array<mixed>  $event
     * @return array<mixed>
     */
    private function addLivewire(array $event, Request $request, Route $route): array
    {
        $name = self::livewireComponent($request);
        if ($name === null) {
            return $event;
        }
        if (($event['transaction'] ?? null) === self::transaction($request, $route)) {
            $event['transaction'] = 'livewire ' . $name;
        }
        $event['contexts'] = (is_array($event['contexts'] ?? null) ? $event['contexts'] : []) + ['livewire' => ['component' => $name]];

        return $event;
    }

    private static function livewireComponent(Request $request): ?string
    {
        if (! $request->headers->has('X-Livewire')) {
            return null;
        }
        $components = $request->json('components');
        $snapshot = is_array($components) && count($components) === 1 ? Arr::get($components, '0.snapshot') : null;
        $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : null;
        $name = is_array($snapshot) ? Arr::get($snapshot, 'memo.name') : null;

        // The browser sends the name, so only the characters of a name are valid.
        return is_string($name) && preg_match('~^[\w.:/\-]{1,150}$~D', $name) === 1 ? $name : null;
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
            $event = $this->addLivewire($event, $request, $route);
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
