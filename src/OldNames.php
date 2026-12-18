<?php

declare(strict_types=1);

namespace Mothtrap\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Env;
use Mothtrap\SdkLogger;

/**
 * The fallbacks for the names of rustybar-laravel 0.1, until version 1.0.0:
 *
 * - The old config file config/rustybar.php. When the app has no
 *   config/mothtrap.php, the SDK reads the old file.
 * - The old env names RUSTYBAR_*. config/mothtrap.php reads them when the
 *   MOTHTRAP_* name is not set.
 *
 * Each fallback logs one warning when the app starts.
 */
final class OldNames
{
    /** The env names of config/mothtrap.php, with no prefix. */
    public const ENV_NAMES = [
        'URL', 'KEY', 'ENABLED', 'ENVIRONMENT', 'RELEASE', 'SAMPLE_RATE', 'SEND_USER_EMAIL',
        'SEND_USER_NAME', 'SEND_USER_IP', 'REQUEST_BODY', 'MODE', 'CACHE_STORE',
    ];

    public static function apply(Repository $config, ?SdkLogger $logger = null): void
    {
        $logger ??= new SdkLogger();

        $old = $config->get('rustybar');
        if (is_array($old)) {
            if (! is_array($config->get('mothtrap'))) {
                $config->set('mothtrap', $old);
            }
            $logger->error('config/rustybar.php is deprecated. Rename it to config/mothtrap.php, or run php artisan vendor:publish --tag=mothtrap-config. Version 1.0.0 stops reading the old file.');
        }

        $names = self::oldEnvNames();
        if ($names !== []) {
            $logger->error(sprintf(
                'The env names %s are deprecated. Rename them to %s. Version 1.0.0 stops reading the old names.',
                implode(', ', $names),
                implode(', ', array_map(static fn(string $name): string => 'MOTHTRAP_' . substr($name, strlen('RUSTYBAR_')), $names)),
            ));
        }
    }

    /**
     * The RUSTYBAR_* names that are set while their MOTHTRAP_* names are not.
     *
     * @return list<string>
     */
    public static function oldEnvNames(): array
    {
        $names = [];
        foreach (self::ENV_NAMES as $name) {
            if (Env::get('MOTHTRAP_' . $name) === null && Env::get('RUSTYBAR_' . $name) !== null) {
                $names[] = 'RUSTYBAR_' . $name;
            }
        }

        return $names;
    }
}
