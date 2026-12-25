<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Integrations;

use Illuminate\Contracts\Events\Dispatcher;
use Mothtrap\Laravel\MothtrapManager;

/**
 * Octane keeps the app between requests. Each request, task and tick starts
 * with a clean scope and no pushed scope (audit P17). The package sends after
 * the user has the response, and never before.
 */
final class OctaneIntegration
{
    private const EVENTS = 'Laravel\Octane\Events\\';

    private bool $inTask = false;

    /**
     * @param  bool  $ticks  True when Octane sends a tick to the task workers each second (octane.tick).
     */
    public function __construct(
        private readonly MothtrapManager $manager,
        private readonly SendGate $gate,
        private readonly QueueIntegration $queue,
        private readonly EventContext $context,
        private readonly bool $ticks = true,
    ) {}

    public function register(Dispatcher $events): void
    {
        foreach (['RequestReceived', 'TaskReceived', 'TickReceived'] as $name) {
            $events->listen(self::EVENTS . $name, $this->gate->listener(function () use ($name): void {
                $this->end();
                $this->manager->reset();
                $this->manager->eventUser()->auth()->forget();
                $this->inTask = $name === 'TaskReceived';
                $this->context->setHasRequest($name === 'RequestReceived');
                $this->gate->close();
            }));
        }
        // The oldest versions of Octane do not have the event OperationReleased.
        $endOfRequest = class_exists(self::EVENTS . 'OperationReleased') ? 'OperationReleased' : 'RequestTerminated';
        foreach (['RequestTerminated', 'TickTerminated'] as $name) {
            $events->listen(self::EVENTS . $name, $this->gate->listener(function (): void {
                $this->end();
                $this->gate->flush();
            }));
        }
        // A request can wait for the result of a task, and Octane gives the
        // result after these events. So the events of a task wait for the
        // next tick. With no ticks, the package sends here.
        foreach (['TaskTerminated', 'WorkerErrorOccurred', 'OperationReleased'] as $name) {
            $events->listen(self::EVENTS . $name, $this->gate->listener(function (): void {
                $this->end();
                if (! $this->inTask || ! $this->ticks) {
                    $this->gate->flush();
                }
            }));
        }
        $events->listen(self::EVENTS . $endOfRequest, $this->gate->listener(function (): void {
            $this->context->setHasRequest(false);
        }));
        $events->listen(self::EVENTS . 'WorkerStopping', $this->gate->listener(function (): void {
            $this->end();
            $this->gate->flush();
        }));
    }

    private function end(): void
    {
        $this->queue->endAllJobs();
        $this->gate->openAll();
    }
}
