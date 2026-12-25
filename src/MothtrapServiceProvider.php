<?php

declare(strict_types=1);

namespace Mothtrap\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\LogManager;
use Illuminate\Support\ServiceProvider;
use Monolog\Level as MonologLevel;
use Monolog\Logger;
use Mothtrap\Client;
use Mothtrap\ErrorHandler;
use Mothtrap\Laravel\Console\DeployCommand;
use Mothtrap\Laravel\Console\TestCommand;
use Mothtrap\Laravel\Integrations\AppExceptions;
use Mothtrap\Laravel\Integrations\BreadcrumbIntegration;
use Mothtrap\Laravel\Integrations\ConsoleIntegration;
use Mothtrap\Laravel\Integrations\EventContext;
use Mothtrap\Laravel\Integrations\OctaneIntegration;
use Mothtrap\Laravel\Integrations\QueueIntegration;
use Mothtrap\Laravel\Integrations\SendGate;
use Mothtrap\Laravel\Logging\ChannelNames;
use Mothtrap\Laravel\Logging\MothtrapLogHandler;
use Mothtrap\Level;
use Mothtrap\Mothtrap as GlobalMothtrap;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;

final class MothtrapServiceProvider extends ServiceProvider
{
    private EarlyCalls $early;

    public function register(): void
    {
        OldNames::apply($this->app->make('config'), ClientFactory::setupLogger($this->app));
        $this->mergeConfigFrom(__DIR__ . '/../config/mothtrap.php', 'mothtrap');

        $this->app->singleton(MothtrapManager::class, static function (Container $app): MothtrapManager {
            return new MothtrapManager(ClientFactory::make($app));
        });
        $this->app->singleton(Client::class, static fn(Container $app): Client => $app->make(MothtrapManager::class)->client());

        // An exception or a log line can come before boot(), from register()
        // of a provider of the app. Both callbacks make no object now.
        $this->early = new EarlyCalls($this->connect(...));
        $this->registerExceptionHandler($this->early);
        $this->registerLogDriver($this->early);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/mothtrap.php' => $this->app->configPath('mothtrap.php')], 'mothtrap-config');
            $this->commands([TestCommand::class, DeployCommand::class]);
        }

        $this->connect();
    }

    /**
     * Makes the client and connects it to the app, one time. boot() calls it.
     * After an exception in register(), the end of the process calls it.
     */
    private function connect(): void
    {
        if ($this->early->isReady()) {
            return;
        }
        try {
            $this->connectClient();
            $this->early->start();
        } catch (Throwable $error) {
            ClientFactory::setupLogger($this->app)->setup('The SDK failed to start: ' . $error->getMessage());
        }
    }

    private function connectClient(): void
    {
        $manager = $this->app->make(MothtrapManager::class);
        $client = $manager->client();
        GlobalMothtrap::setClient($client);
        // currentUser() also works when the SDK is off.
        $manager->eventUser()->connect($this->app);
        if (! $client->isEnabled()) {
            return;
        }

        /** @var Dispatcher $events */
        $events = $this->app->make('events');
        $config = $this->config();
        $stacks = ChannelNames::stacksWithNoName($this->app->make('config')->get('logging.channels'), $client->options->ignoreLoggers, self::environment($this->app));
        foreach ($stacks as $stack) {
            $client->logger()->setup("The option ignore_loggers has the channel {$stack}, but a stack gives no name to its log lines. Add 'name' => '{$stack}' to this channel in config/logging.php.");
        }
        $breadcrumbs = is_array($config['breadcrumbs'] ?? null) ? $config['breadcrumbs'] : [];
        $gate = new SendGate($client);
        // The event gets the data of the job before EventContext cleans it.
        $failures = $manager->failures();
        $failures->register();
        $authUser = $manager->eventUser()->auth();
        $queue = new QueueIntegration($this->app, $client, $gate, $failures, $authUser, (bool) ($breadcrumbs['queue'] ?? true));
        $context = new EventContext($this->app, $manager, $gate, (bool) ($config['send_app_context'] ?? true));
        $context->register($events);
        $queue->register($events);
        (new ConsoleIntegration($this->app, $client, $gate, $failures, $authUser, (bool) ($breadcrumbs['commands'] ?? true)))->register($events);
        (new BreadcrumbIntegration($client, $gate, $breadcrumbs))->register($events);
        (new OctaneIntegration($manager, $gate, $queue, $context, (bool) $this->app->make('config')->get('octane.tick', true)))->register($events);

        $this->app->terminating(static function () use ($gate): void {
            $gate->flush();
        });
        // A fatal error, exit() or dd() skips the terminate phase. The SDK
        // then ends the response of PHP-FPM before it sends. Laravel reports a
        // fatal error in its own shutdown function, which PHP runs before
        // this one.
        ErrorHandler::registerFlush($client);
    }

    private function registerExceptionHandler(EarlyCalls $early): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function (mixed $handler) use ($early): void {
            if (! is_object($handler) || ! method_exists($handler, 'reportable')) {
                return;
            }
            $app = $this->app;
            $handler->reportable(static function (Throwable $exception) use ($app, $early): void {
                if (ConsoleIntegration::isTypingError($exception)) {
                    if ($early->isReady()) {
                        $app->make(Client::class)->explainDrop('a person typed a command line that is not valid');
                    }

                    return;
                }
                $handled = AppExceptions::isReportCall();
                $early->run(static function () use ($app, $exception, $handled): void {
                    // Laravel reports a PHP fatal error at shutdown as a FatalError.
                    if ($exception instanceof FatalError) {
                        $app->make(Client::class)->captureException($exception, ['type' => 'php.shutdown', 'handled' => false, 'synthetic' => true], Level::Fatal);

                        return;
                    }
                    $app->make(Client::class)->captureException(
                        $exception,
                        ['type' => 'laravel.exception_handler', 'handled' => $handled],
                        (new AppExceptions($app))->level($exception),
                    );
                });
            });
        });
    }

    private function registerLogDriver(EarlyCalls $early): void
    {
        // Octane gives the container of one request to the log manager, and
        // empties it after the request. The log channel stays, so it must get
        // the client from the container of the provider.
        $client = fn(): Client => $this->app->make(Client::class);
        $this->callAfterResolving('log', static function (mixed $log) use ($early, $client): void {
            if (! $log instanceof LogManager) {
                return;
            }
            $log->extend('mothtrap', function (Container $app, array $config) use ($early, $client): Logger {
                $level = MothtrapServiceProvider::monologLevel($config['level'] ?? null);
                $bubble = (bool) ($config['bubble'] ?? true);
                $name = is_string($config['name'] ?? null) ? $config['name'] : 'mothtrap';
                $keys = ChannelNames::current($config, $app->make('config')->get('logging.channels'));
                $handler = new MothtrapLogHandler($client, $level, $bubble, $name, $early, $keys);

                return new Logger($name, [$handler]);
            });
        });
    }

    /**
     * The name that the log manager gives to a channel with no name.
     */
    private static function environment(Container $app): string
    {
        $name = $app->bound('env') ? $app->make('env') : null;

        return is_string($name) ? $name : 'production';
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
        $config = $this->app->make('config')->get('mothtrap');

        /** @var array<string, mixed> */
        return is_array($config) ? $config : [];
    }
}
