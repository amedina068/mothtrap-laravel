<?php

declare(strict_types=1);

namespace Rustybar\Laravel\Integrations;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Events\RouteMatched;
use Rustybar\Client;
use Rustybar\Level;
use Throwable;

/**
 * The Laravel breadcrumbs: logs, cache, the HTTP client, routes and SQL
 * queries. Queries are off by default, and their bindings are off too.
 */
final class BreadcrumbIntegration
{
    /**
     * @param  array<mixed>  $config  The breadcrumbs key of config/rustybar.php.
     */
    public function __construct(private readonly Client $client, private readonly array $config) {}

    private function on(string $name, bool $default): bool
    {
        return (bool) ($this->config[$name] ?? $default);
    }

    public function register(Dispatcher $events): void
    {
        if ($this->on('logs', true)) {
            $events->listen(MessageLogged::class, function (MessageLogged $event): void {
                $data = [];
                $exception = null;
                foreach ($event->context as $key => $value) {
                    if ($key === 'exception') {
                        $exception = $value;
                    } else {
                        $data[(string) $key] = $value;
                    }
                }
                if ($exception instanceof Throwable) {
                    $data['exception'] = $exception::class;
                }
                $this->client->addBreadcrumb($event->message, 'log', 'default', Level::fromLogLevel($event->level), $data);
            });
        }

        if ($this->on('cache', true)) {
            $events->listen(CacheHit::class, fn(CacheHit $event) => $this->cache('hit', $event->key));
            $events->listen(CacheMissed::class, fn(CacheMissed $event) => $this->cache('missed', $event->key));
            $events->listen(KeyWritten::class, fn(KeyWritten $event) => $this->cache('written', $event->key));
            $events->listen(KeyForgotten::class, fn(KeyForgotten $event) => $this->cache('forgotten', $event->key));
        }

        if ($this->on('http_client', true)) {
            $events->listen(ResponseReceived::class, function (ResponseReceived $event): void {
                $status = $event->response->status();
                $this->client->addBreadcrumb(
                    '',
                    'http.client',
                    'http',
                    $status >= 500 ? Level::Error : ($status >= 400 ? Level::Warning : Level::Info),
                    ['method' => $event->request->method(), 'url' => $event->request->url(), 'status_code' => $status],
                );
            });
            $events->listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
                $this->client->addBreadcrumb(
                    'Connection failed',
                    'http.client',
                    'http',
                    Level::Error,
                    ['method' => $event->request->method(), 'url' => $event->request->url()],
                );
            });
        }

        if ($this->on('routes', true)) {
            $events->listen(RouteMatched::class, function (RouteMatched $event): void {
                $this->client->addBreadcrumb(
                    EventContext::transaction($event->request, $event->route),
                    'route',
                    'navigation',
                );
            });
        }

        if ($this->on('queries', false)) {
            $bindings = $this->on('query_bindings', false);
            $events->listen(QueryExecuted::class, function (QueryExecuted $event) use ($bindings): void {
                $data = ['connection' => $event->connectionName, 'time_ms' => $event->time];
                if ($bindings) {
                    $data['bindings'] = $event->bindings;
                }
                $this->client->addBreadcrumb($event->sql, 'db.sql.query', 'query', Level::Info, $data);
            });
        }
    }

    private function cache(string $action, string $key): void
    {
        $this->client->addBreadcrumb(sprintf('Cache %s: %s', $action, $key), 'cache', 'default', Level::Debug);
    }
}
