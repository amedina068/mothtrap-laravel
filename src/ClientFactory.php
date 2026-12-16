<?php

declare(strict_types=1);

namespace Rustybar\Laravel;

use Closure;
use Illuminate\Contracts\Container\Container;
use Rustybar\Client;
use Rustybar\Options;
use Rustybar\SdkLogger;
use Rustybar\Transport\TransportInterface;
use Throwable;

/**
 * Makes the client from config/rustybar.php.
 */
final class ClientFactory
{
    public const VERSION = '0.1.0';

    public const SDK_NAME = 'rustybar.php.laravel';

    public static function make(Container $app): Client
    {
        $config = $app->make('config')->get('rustybar');
        $config = is_array($config) ? $config : [];

        try {
            return new Client(new Options(self::options($app, $config)));
        } catch (Throwable $error) {
            (new SdkLogger())->error('The configuration in config/rustybar.php is not valid, so the SDK is off: ' . $error->getMessage());

            return new Client(new Options(['enabled' => false, 'release' => null]));
        }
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
            'enabled' => filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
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
            'max_breadcrumbs' => $config['max_breadcrumbs'] ?? 50,
            'mode' => $config['mode'] ?? 'auto',
            'timeout' => $config['timeout'] ?? 2.0,
            'connect_timeout' => $config['connect_timeout'] ?? 1.0,
            'project_root' => $app instanceof \Illuminate\Contracts\Foundation\Application ? $app->basePath() : null,
            'register_error_handlers' => false,
            'collect_request' => false,
            'before_send' => self::callable($app, $config['before_send'] ?? null),
            'state_store' => new CacheStateStore($app, is_string($config['cache_store'] ?? null) ? $config['cache_store'] : null),
            'sdk' => [
                'name' => self::SDK_NAME,
                'version' => self::VERSION,
                'packages' => [['name' => 'composer:rustybar/rustybar-laravel', 'version' => self::VERSION]],
            ],
        ];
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

        throw new \InvalidArgumentException('rustybar.before_send must be an invokable class name or a [class, method] pair.');
    }
}
