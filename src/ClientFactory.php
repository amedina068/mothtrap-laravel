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
    public const VERSION = '0.5.0';

    public const SDK_NAME = 'mothtrap.php.laravel';

    public static function make(Container $app): Client
    {
        $config = $app->make('config')->get('mothtrap');
        $config = is_array($config) ? $config : [];

        try {
            // The options call code of the app: the release and before_send.
            if (! self::isTurnedOn($config)) {
                return new Client(new Options(['enabled' => false, 'release' => null]));
            }

            return new Client(new Options(self::options($app, $config)));
        } catch (Throwable $error) {
            // Another error comes from the host or from a service of the app.
            $problem = $error instanceof InvalidArgumentException ? 'The configuration in config/mothtrap.php is not valid' : 'The SDK failed to start';
            self::setupLogger($app)->setup($problem . ', so the SDK is off: ' . $error->getMessage());

            return new Client(new Options(['enabled' => false, 'release' => null]));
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
            $release = $release();
        }
        $options = [
            'url' => $config['url'] ?? null,
            'key' => $config['key'] ?? null,
            'enabled' => self::isTurnedOn($config),
            'environment' => $config['environment'] ?? 'production',
            'release' => is_string($release) && $release !== '' ? $release : null,
            'sample_rate' => $config['sample_rate'] ?? 1.0,
            'send_user_email' => $config['send_user_email'] ?? false,
            'send_user_name' => $config['send_user_name'] ?? false,
            'send_user_ip' => $config['send_user_ip'] ?? false,
            'request_body' => $config['request_body'] ?? 'never',
            'request_headers' => $config['request_headers'] ?? [],
            'scrub_fields' => $config['scrub_fields'] ?? [],
            'ignore_exceptions' => $config['ignore_exceptions'] ?? [],
            'in_app_include' => $config['in_app_include'] ?? [],
            'in_app_exclude' => $config['in_app_exclude'] ?? [],
            'attach_stacktrace' => $config['attach_stacktrace'] ?? false,
            'max_breadcrumbs' => $config['max_breadcrumbs'] ?? 50,
            'mode' => $config['mode'] ?? 'auto',
            'timeout' => $config['timeout'] ?? 2.0,
            'connect_timeout' => $config['connect_timeout'] ?? 1.0,
            'outage_pause' => $config['outage_pause'] ?? 60,
            'max_buffer_items' => $config['max_buffer_items'] ?? 500,
            'max_buffer_bytes' => $config['max_buffer_bytes'] ?? 5 * 1024 * 1024,
            'project_root' => self::basePath($app),
            'register_error_handlers' => false,
            'collect_request' => false,
            'before_send' => self::callable($app, $config['before_send'] ?? null),
            // null is the default store of the core: private files in the
            // temporary folder, which all the processes of the server share.
            'state_store' => is_string($config['cache_store'] ?? null) && $config['cache_store'] !== '' ? new CacheStateStore($app, $config['cache_store']) : null,
            'sdk' => [
                'name' => self::SDK_NAME,
                'version' => self::VERSION,
                'packages' => [['name' => 'composer:mothtrap/mothtrap-laravel', 'version' => self::VERSION]],
            ],
        ];
        // null is the host name. false or an empty text sends no name.
        $serverName = $config['server_name'] ?? null;
        if ($serverName !== null) {
            $options['server_name'] = is_string($serverName) ? $serverName : null;
        }
        // The core 0.6.0 refuses an option that it does not know. Remove the
        // condition when composer.json requires the core ^0.7.
        if (property_exists(Options::class, 'sendExceptionProperties')) {
            $options['send_exception_properties'] = $config['send_exception_properties'] ?? false;
        }
        if ($app->bound(TransportInterface::class)) {
            $options['transport'] = $app->make(TransportInterface::class);
        }

        return $options;
    }

    private static function callable(Container $app, mixed $value): ?Closure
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

        throw new InvalidArgumentException('mothtrap.before_send must be an invokable class name or a [class, method] pair.');
    }
}
