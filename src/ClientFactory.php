<?php

declare(strict_types=1);

namespace Mothtrap\Laravel;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Mothtrap\Client;
use Mothtrap\Options;
use Mothtrap\SdkLogger;
use Mothtrap\Transport\TransportInterface;
use Throwable;

/**
 * Makes the client from config/mothtrap.php.
 */
final class ClientFactory
{
    public const VERSION = '0.8.0';

    public const SDK_NAME = 'mothtrap.php.laravel';

    /** The keys of config/mothtrap.php that are not options of the core. */
    private const PACKAGE_KEYS = ['breadcrumbs', 'cache_store', 'send_app_context', 'user'];

    /** The options of the core that this package sets, because Laravel does this work. */
    private const NO_EFFECT = ['register_error_handlers', 'error_types', 'capture_error_types', 'collect_request', 'sdk'];

    /** The options that options() reads one by one. */
    private const OWN_OPTIONS = [
        ...self::NO_EFFECT, 'url', 'key', 'debug', 'enabled', 'environment', 'release', 'server_name', 'before_send', 'before_breadcrumb',
        'logger', 'http_client', 'state_store', 'transport',
    ];

    /**
     * With a wrong value of one of these options, the SDK stays off. It cannot
     * send with no URL and no key. The other two protect the data of the app.
     */
    private const NO_DEFAULT = ['url', 'key', 'before_send', 'scrub_fields'];

    /** The options that are true when they have no value. A text that is not a boolean must not turn them off. */
    private const ON_BY_DEFAULT = ['scrub', 'compress', 'flush_after_response'];

    public static function make(Container $app): Client
    {
        $config = $app->make('config')->get('mothtrap');
        $config = is_array($config) ? $config : [];

        try {
            // The options call code of the app: the release and before_send.
            if (! self::isTurnedOn($config)) {
                return new Client(new Options(['enabled' => false, 'release' => null, 'debug' => $config['debug'] ?? false]));
            }
            $keys = self::keysWithNoEffect($config);
            if ($keys !== []) {
                self::setupLogger($app)->setup('These keys of config/mothtrap.php have no effect: ' . implode(', ', $keys) . '. Compare them with the README.');
            }

            return new Client(new Options(self::options($app, $config)));
        } catch (Throwable $error) {
            // Another error comes from the host or from a service of the app.
            $problem = $error instanceof InvalidArgumentException ? 'The configuration in config/mothtrap.php is not valid' : 'The SDK failed to start';
            self::setupLogger($app)->setup($problem . ', so the SDK is off: ' . $error->getMessage());

            return (new Client(new Options(['enabled' => false, 'release' => null, 'debug' => $config['debug'] ?? false])))
                ->setOffCause($error instanceof InvalidArgumentException
                    ? 'the configuration in config/mothtrap.php is not valid. Another line has the error'
                    : 'the SDK failed to start. Another line has the error');
        }
    }

    /**
     * @param  array<mixed>  $config
     */
    public static function isTurnedOn(array $config): bool
    {
        return filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Logs a problem that each web request finds again. It goes to the PHP
     * error log one time in an hour, and never to a log channel of the app,
     * because such a channel can send to Mothtrap.
     */
    public static function setupLogger(Container $app): SdkLogger
    {
        return SdkLogger::withoutClient(null, self::basePath($app) ?? '');
    }

    private static function basePath(Container $app): ?string
    {
        return $app instanceof Application ? $app->basePath() : null;
    }

    /**
     * @param  array<mixed>  $config
     * @return array<string, mixed>
     */
    public static function options(Container $app, array $config): array
    {
        $release = $config['release'] ?? null;
        if ($release instanceof Closure) {
            $release = self::orDefault($app, 'release', static fn(): mixed => $release());
        }
        // An option with no value keeps the default of the core. So a new option
        // also works with an old config cache. The core reads the environment
        // for some options that are absent, so $options gives them always: an
        // app can turn the SDK off with null.
        $options = array_filter(
            array_intersect_key($config, array_flip(array_diff(Options::NAMES, self::OWN_OPTIONS))),
            static fn(mixed $value): bool => $value !== null,
        );
        foreach (self::ON_BY_DEFAULT as $name) {
            if (isset($options[$name]) && ($options[$name] === '' || filter_var($options[$name], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null)) {
                self::tellWrongValue($app, $name, "The option {$name} must be true or false.");
                unset($options[$name]);
            }
        }
        $options = [
            'url' => $config['url'] ?? null,
            'key' => $config['key'] ?? null,
            'debug' => $config['debug'] ?? false,
            'enabled' => self::isTurnedOn($config),
            'environment' => $config['environment'] ?? 'production',
            'release' => is_string($release) && $release !== '' ? $release : null,
            'register_error_handlers' => false,
            'collect_request' => false,
            'before_send' => self::callable($app, 'before_send', $config['before_send'] ?? null),
            'before_breadcrumb' => self::orDefault($app, 'before_breadcrumb', static fn(): ?Closure => self::callable($app, 'before_breadcrumb', $config['before_breadcrumb'] ?? null)),
            'logger' => self::orDefault($app, 'logger', static fn(): ?Closure => self::callable($app, 'logger', $config['logger'] ?? null)),
            'http_client' => self::orDefault($app, 'http_client', static fn(): mixed => self::service($app, $config['http_client'] ?? null)),
            // null is the default store of the core: private files in the
            // temporary folder, which all the processes of the server share.
            'state_store' => is_string($config['cache_store'] ?? null) && $config['cache_store'] !== ''
                ? new CacheStateStore($app, $config['cache_store'])
                : self::orDefault($app, 'state_store', static fn(): mixed => self::service($app, $config['state_store'] ?? null)),
            'sdk' => [
                'name' => self::SDK_NAME,
                'version' => self::VERSION,
                'packages' => [['name' => 'composer:mothtrap/mothtrap-laravel', 'version' => self::VERSION]],
            ],
        ] + $options + ['project_root' => self::basePath($app)];
        // null is the host name. false or an empty text sends no name.
        $serverName = $config['server_name'] ?? null;
        if ($serverName !== null) {
            $options['server_name'] = is_string($serverName) ? $serverName : null;
        }
        if ($app->bound(TransportInterface::class)) {
            $options['transport'] = $app->make(TransportInterface::class);
        } elseif (isset($config['transport'])) {
            $options['transport'] = self::orDefault($app, 'transport', static fn(): mixed => self::service($app, $config['transport']));
        }

        return self::withoutWrongValues($app, $options);
    }

    /**
     * Version 0.6.0 ignored many keys. So a wrong value in an old config must
     * not turn the SDK off after an update.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function withoutWrongValues(Container $app, array $options): array
    {
        try {
            new Options($options);

            return $options;
        } catch (InvalidArgumentException) {
        }
        foreach (array_diff_key($options, array_flip(self::NO_DEFAULT)) as $name => $value) {
            try {
                new Options([$name => $value] + ['url' => null, 'key' => null, 'environment' => null, 'release' => null, 'project_root' => null]);
            } catch (InvalidArgumentException $error) {
                self::tellWrongValue($app, $name, $error->getMessage());
                unset($options[$name]);
            }
        }

        // With no value here, the core reads another source for these two.
        return $options + ['environment' => 'production', 'project_root' => self::basePath($app)];
    }

    /**
     * Runs code of the app that gives the value of an option. If the code
     * fails, the option keeps its default.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private static function orDefault(Container $app, string $option, Closure $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $error) {
            self::tellWrongValue($app, $option, $error->getMessage());

            return null;
        }
    }

    private static function tellWrongValue(Container $app, string $option, string $cause): void
    {
        self::setupLogger($app)->setup("The value of {$option} in config/mothtrap.php is not valid, so the default applies: {$cause}");
    }

    /**
     * The keys of the config that change nothing, for example a key with a
     * typing error.
     *
     * @internal
     *
     * @param  array<mixed>  $config
     * @return list<string>
     */
    public static function keysWithNoEffect(array $config): array
    {
        $known = array_diff([...Options::NAMES, ...self::PACKAGE_KEYS], self::NO_EFFECT);

        return array_values(array_diff(array_map(strval(...), array_keys($config)), $known));
    }

    /**
     * An object, or the name of a class or of a service in the container.
     */
    private static function service(Container $app, mixed $value): mixed
    {
        return is_string($value) && $value !== '' ? $app->make($value) : ($value === '' ? null : $value);
    }

    private static function callable(Container $app, string $option, mixed $value): ?Closure
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof Closure) {
            return $value;
        }
        if (is_string($value) && class_exists($value)) {
            $instance = $app->make($value);
            if (is_callable($instance)) {
                return Closure::fromCallable($instance);
            }
        }
        if (is_array($value) && count($value) === 2 && is_string($value[0] ?? null) && is_string($value[1] ?? null)) {
            $callable = [$app->make($value[0]), $value[1]];
            if (is_callable($callable)) {
                return Closure::fromCallable($callable);
            }
        }

        throw new InvalidArgumentException("mothtrap.{$option} must be an invokable class name or a [class, method] pair.");
    }
}
