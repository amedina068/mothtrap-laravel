<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Logging;

use Illuminate\Log\LogManager;
use Mothtrap\Patterns;

/**
 * Finds the names of the log channels for the option ignore_loggers.
 *
 * @internal
 */
final class ChannelNames
{
    /**
     * The keys in config/logging.php of the channel that the log manager makes
     * now. The log manager gives only the config of the channel to its driver.
     * Two channels can have the same config, so the call stack comes first.
     *
     * @param  array<mixed>  $config  The config of the channel.
     * @param  mixed  $channels  The value of logging.channels.
     * @return list<string>
     */
    public static function current(array $config, mixed $channels): array
    {
        foreach (function_exists('debug_backtrace') ? debug_backtrace(0, 8) : [] as $frame) {
            if ($frame['function'] === 'resolve' && is_a($frame['class'] ?? '', LogManager::class, true) && is_string($frame['args'][0] ?? null)) {
                return [$frame['args'][0]];
            }
        }

        return array_map(strval(...), array_keys(is_array($channels) ? $channels : [], $config, true));
    }

    /**
     * The stacks that ignore_loggers names, but that have no name in their log
     * lines. A stack with no "name" gives the environment as the name.
     *
     * @param  mixed  $channels  The value of logging.channels.
     * @return list<string>
     */
    public static function stacksWithNoName(mixed $channels, Patterns $ignored, string $environment): array
    {
        $channels = is_array($channels) ? $channels : [];
        $found = [];
        foreach ($ignored->isEmpty() || $ignored->match($environment) ? [] : $channels as $key => $config) {
            if (is_array($config) && ($config['driver'] ?? null) === 'stack' && ! isset($config['name'])
                && $ignored->match((string) $key) && self::hasMothtrap($config, $channels, 0)) {
                $found[] = (string) $key;
            }
        }

        return $found;
    }

    /**
     * @param  array<mixed>  $config
     * @param  array<mixed>  $channels
     */
    private static function hasMothtrap(array $config, array $channels, int $depth): bool
    {
        if (($config['driver'] ?? null) !== 'stack' || $depth > 5) {
            return ($config['driver'] ?? null) === 'mothtrap';
        }
        $names = $config['channels'] ?? [];
        foreach (is_string($names) ? explode(',', $names) : (is_array($names) ? $names : []) as $name) {
            $inner = is_string($name) ? $channels[trim($name)] ?? null : null;
            if (is_array($inner) && self::hasMothtrap($inner, $channels, $depth + 1)) {
                return true;
            }
        }

        return false;
    }
}
