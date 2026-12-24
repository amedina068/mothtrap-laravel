<?php

declare(strict_types=1);

namespace Mothtrap\Laravel;

use Closure;

/**
 * Keeps the calls of the exception handler and of the log channel until the
 * SDK is ready. The providers of the app can report an exception or write a
 * log line in register(). At that time, another provider can still change the
 * config or bind a transport. So the SDK makes its client only at boot().
 *
 * If boot() never comes, for example after an exception in register(), PHP
 * makes the client at the end of the process.
 *
 * @internal
 */
final class EarlyCalls
{
    private const MAX_CALLS = 100;

    /** @var list<Closure(): void> */
    private array $calls = [];

    private bool $ready = false;

    /**
     * @param  Closure(): void  $connect  Makes the client, then calls start().
     */
    public function __construct(private readonly Closure $connect) {}

    public function isReady(): bool
    {
        return $this->ready;
    }

    /**
     * @param  Closure(): void  $call
     */
    public function run(Closure $call): void
    {
        if ($this->ready) {
            $call();

            return;
        }
        if ($this->calls === [] && function_exists('register_shutdown_function')) {
            register_shutdown_function($this->connect);
        }
        if (count($this->calls) < self::MAX_CALLS) {
            $this->calls[] = $call;
        }
    }

    /**
     * Runs the calls in their order. So a log line of an exception and the
     * report of the same exception still make one event.
     */
    public function start(): void
    {
        $this->ready = true;
        $calls = $this->calls;
        $this->calls = [];
        foreach ($calls as $call) {
            $call();
        }
    }
}
