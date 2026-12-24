<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Closure;
use Mothtrap\Client;
use Throwable;

/**
 * Decides when the package can send. The gate is closed while the code of the
 * app runs under a time limit or while a user waits: in a queue job and in an
 * Octane request. A send that waits for a slow server then cannot use the
 * time of the job or of the user.
 */
final class SendGate
{
    private int $closed = 0;

    public function __construct(private readonly Client $client) {}

    /**
     * The calls can be nested, for example for a sync job inside a job.
     */
    public function close(): void
    {
        $this->closed++;
        $this->client->holdAutoFlush();
    }

    public function open(): void
    {
        if ($this->closed > 0) {
            $this->closed--;
            $this->client->releaseAutoFlush();
        }
    }

    public function openAll(): void
    {
        while ($this->closed > 0) {
            $this->open();
        }
    }

    /**
     * Sends the buffered events, but only when the gate is open.
     */
    public function flush(): void
    {
        if ($this->closed === 0) {
            $this->client->flush();
        }
    }

    /**
     * Makes an event listener that never throws. An exception in a listener
     * of JobProcessing, for example, makes the job fail.
     *
     * @template T
     *
     * @param  Closure(T): void  $listener
     * @return Closure(T): void
     */
    public function listener(Closure $listener): Closure
    {
        $client = $this->client;

        return static function (mixed $event = null) use ($listener, $client): void {
            try {
                $listener($event);
            } catch (Throwable $error) {
                $client->logger()->error('An event listener failed: ' . $error->getMessage());
            }
        };
    }
}
