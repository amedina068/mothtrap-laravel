<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Exceptions\ReportableHandler;
use Mothtrap\Laravel\MothtrapServiceProvider;
use Mothtrap\Level;
use ReflectionMethod;
use Throwable;

/**
 * Reads what the exception handler of the app knows about an exception: its
 * level, its context, and if the code of the app caught it.
 *
 * @internal
 */
final class AppExceptions
{
    public function __construct(private readonly Container $app) {}

    /**
     * True when the app called report() for the exception, for example in a
     * catch block. Call it in the callback of reportable(). For an exception
     * that nobody caught, Laravel calls the handler with no helper.
     */
    public static function isReportCall(): bool
    {
        if (! function_exists('debug_backtrace')) {
            return false;
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $frame) {
            $class = $frame['class'] ?? null;
            if ($class === null && $frame['function'] !== 'call_user_func') {
                return $frame['function'] === 'report';
            }
            if ($class !== null && ! in_array($class, [self::class, MothtrapServiceProvider::class, ReportableHandler::class], true)
                && ! is_a($class, ExceptionHandler::class, true)) {
                return false;
            }
        }

        return false;
    }

    /**
     * The level that the app set with $exceptions->level(), or null. It runs
     * while Laravel reports an exception, so it never throws.
     */
    public function level(Throwable $exception): ?Level
    {
        try {
            $handler = $this->handler();
        } catch (Throwable) {
            return null;
        }
        $levels = $handler === null ? null : get_mangled_object_vars($handler)["\0*\0levels"] ?? null;
        foreach (is_array($levels) ? $levels : [] as $class => $level) {
            if (is_string($class) && $exception instanceof $class) {
                return is_string($level) ? Level::fromLogLevel($level) : null;
            }
        }

        return null;
    }

    /**
     * The result of context() of the exception and of buildContextUsing(). It
     * runs code of the app, so it can throw.
     *
     * @return array<mixed>
     */
    public function context(Throwable $exception): array
    {
        $handler = $this->handler();
        if ($handler !== null) {
            $context = (new ReflectionMethod($handler, 'exceptionContext'))->invoke($handler, $exception);
        } else {
            $context = is_callable([$exception, 'context']) ? $exception->context() : [];
        }

        return is_array($context) ? $context : [];
    }

    /**
     * In the console, another package can put its own handler around the
     * handler of the app.
     */
    private function handler(): ?Handler
    {
        $handler = $this->app->make(ExceptionHandler::class);
        for ($depth = 0; $depth < 3 && is_object($handler); $depth++) {
            if ($handler instanceof Handler) {
                return $handler;
            }
            $inner = array_filter(get_mangled_object_vars($handler), static fn(mixed $value): bool => $value instanceof ExceptionHandler);
            $handler = array_shift($inner);
        }

        return null;
    }
}
