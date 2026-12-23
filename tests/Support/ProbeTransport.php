<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Support;

use Closure;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\SendResult;
use Mothtrap\Transport\TransportInterface;

/**
 * Keeps the items in memory and records the state of the app at the time of
 * each send. So a test can prove when the package sends, with no wall times.
 */
final class ProbeTransport implements TransportInterface
{
    /** @var list<mixed> One value of the probe for each send. */
    public array $moments = [];

    private readonly MemoryTransport $memory;

    /**
     * @param  Closure(): mixed  $probe
     */
    public function __construct(private readonly Closure $probe)
    {
        $this->memory = new MemoryTransport();
    }

    /**
     * @return list<SendResult>
     */
    public function send(array $items, array $sdk): array
    {
        $this->moments[] = ($this->probe)();

        return $this->memory->send($items, $sdk);
    }

    /**
     * @return list<array<mixed>>
     */
    public function events(): array
    {
        return $this->memory->events();
    }
}
