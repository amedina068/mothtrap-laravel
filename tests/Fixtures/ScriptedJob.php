<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a closure of the test. $running is the number of the jobs that run.
 */
final class ScriptedJob implements ShouldQueue
{
    use Queueable;

    /** @var array<string, Closure(self): void> */
    public static array $scripts = [];

    /** @var array<string, int> */
    public static array $runs = [];

    public static int $running = 0;

    /** @var (Closure(): void)|null */
    public static ?Closure $failed = null;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public string $name) {}

    public function handle(): void
    {
        self::$runs[$this->name] = (self::$runs[$this->name] ?? 0) + 1;
        self::$running++;
        try {
            (self::$scripts[$this->name])($this);
        } finally {
            self::$running--;
        }
    }

    public function failed(): void
    {
        if (self::$failed !== null) {
            (self::$failed)();
        }
    }

    public static function reset(): void
    {
        self::$failed = null;
        self::$scripts = self::$runs = [];
        self::$running = 0;
    }
}
