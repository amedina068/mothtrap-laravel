<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;
use Mothtrap\Transport\MemoryTransport;
use Mothtrap\Transport\TransportInterface;

/**
 * The AppServiceProvider of the README section "Tests of your app".
 */
final class MemoryTransportProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->runningUnitTests()) {
            $this->app->singleton(TransportInterface::class, MemoryTransport::class);
        }
    }
}
