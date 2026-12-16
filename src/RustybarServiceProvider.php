<?php

declare(strict_types=1);

namespace Rustybar\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\LogManager;
use Illuminate\Support\ServiceProvider;
use Monolog\Level as MonologLevel;
use Monolog\Logger;
use Rustybar\Client;
use Rustybar\Laravel\Console\TestCommand;
use Rustybar\Laravel\Integrations\BreadcrumbIntegration;
use Rustybar\Laravel\Integrations\ConsoleIntegration;
use Rustybar\Laravel\Integrations\EventContext;
use Rustybar\Laravel\Integrations\QueueIntegration;
use Rustybar\Laravel\Logging\RustybarLogHandler;
use Rustybar\Level;
use Rustybar\Rustybar as GlobalRustybar;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

final class RustybarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/rustybar.php', 'rustybar');

        $this->app->singleton(RustybarManager::class, static function (Container $app): RustybarManager {
            return new RustybarManager(ClientFactory::make($app));
        });
        $this->app->singleton(Client::class, static fn(Container $app): Client => $app->make(RustybarManager::class)->client());
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/rustybar.php' => $this->app->configPath('rustybar.php')], 'rustybar-config');
            $this->commands([TestCommand::class]);
        }

        $this->registerLogDriver();

        $manager = $this->app->make(RustybarManager::class);
        $client = $manager->client();
        GlobalRustybar::setClient($client);
        if (! $client->isEnabled()) {
            return;
        }

        $this->registerExceptionHandler();

        /** @var Dispatcher $events */
        $events = $this->app->make('events');
        $config = $this->config();
        $breadcrumbs = is_array($config['breadcrumbs'] ?? null) ? $config['breadcrumbs'] : [];
        (new EventContext($this->app, $manager))->register($events);
        (new QueueIntegration($this->app, $client, (bool) ($breadcrumbs['queue'] ?? true)))->register($events);
        (new ConsoleIntegration($client, (bool) ($breadcrumbs['commands'] ?? true)))->register($events);
        (new BreadcrumbIntegration($client, $breadcrumbs))->register($events);

        $this->app->terminating(static function () use ($client): void {
            $client->flush();
        });
        // A fatal error or exit() skips the terminate phase. Laravel reports a
        // fatal error in its own shutdown function, which PHP runs before
        // this one.
        register_shutdown_function(static function () use ($client): void {
            $client->flush();
        });
    }

    private function registerExceptionHandler(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function (mixed $handler): void {
            if (! is_object($handler) || ! method_exists($handler, 'reportable')) {
                return;
            }
            $app = $this->app;
            $handler->reportable(static function (Throwable $exception) use ($app): void {
                // Laravel reports a PHP fatal error at shutdown as a FatalError.
                if ($exception instanceof FatalError) {
                    $app->make(Client::class)->captureException($exception, ['type' => 'php.shutdown', 'handled' => false, 'synthetic' => true], Level::Fatal);

                    return;
                }
                $app->make(Client::class)->captureException($exception, ['type' => 'laravel.exception_handler', 'handled' => false]);
            });
        });
    }

    private function registerLogDriver(): void
    {
        $this->callAfterResolving('log', static function (mixed $log): void {
            if (! $log instanceof LogManager) {
                return;
            }
            $log->extend('rustybar', function (Container $app, array $config): Logger {
                $level = RustybarServiceProvider::monologLevel($config['level'] ?? null);
                $bubble = (bool) ($config['bubble'] ?? true);
                $name = is_string($config['name'] ?? null) ? $config['name'] : 'rustybar';
                $handler = new RustybarLogHandler($app->make(Client::class), $level, $bubble, $name);

                return new Logger($name, [$handler]);
            });
        });
    }

    /**
     * Reads the level of the log channel. The log manager binds the driver
     * closure to itself, so the closure calls this method by its class name.
     */
    public static function monologLevel(mixed $value): MonologLevel
    {
        return match (is_string($value) ? strtolower($value) : 'warning') {
            'debug' => MonologLevel::Debug,
            'info' => MonologLevel::Info,
            'notice' => MonologLevel::Notice,
            'error' => MonologLevel::Error,
            'critical' => MonologLevel::Critical,
            'alert' => MonologLevel::Alert,
            'emergency' => MonologLevel::Emergency,
            default => MonologLevel::Warning,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $config = $this->app->make('config')->get('rustybar');

        /** @var array<string, mixed> */
        return is_array($config) ? $config : [];
    }
}
